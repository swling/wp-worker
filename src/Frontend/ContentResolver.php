<?php
declare( strict_types=1 );

namespace App\Frontend;

use App\Cache\QueryCache;
use App\DB\Table\Posts;
use App\DB\Table\Terms;
use App\DB\Loader\PostDataLoader;
use App\DB\Query\PostsQuery;
use App\Permission\PostQueryPermission;

/**
 * 前端页面的唯一数据入口。
 *
 * 主题模板不写 SQL，只消费这里取出的 post / term / posts 变量；后续新增展示字段
 * 也只在这里加方法，不在主题里查库。按场景选两条读取路径：详情页单条用 Posts 封装
 * （一次查询，不经 PostsQuery 的扩展点），列表用 PostsQuery（带钩子与 meta / term 预取）。
 * 条件由路由参数拼成白名单字段，未命中一律返回 null / 空数组，由 PageRouter 转 404。
 * 前台只认公开状态，范围与公开 API 共用 PostQueryPermission 的裁决。
 *
 * 列表查询与公开列表接口共用 QueryCache：首页、归档按路由参数缓存查询结果，
 * 表写入递增的代际键与接口侧相同，不需要单独的前端失效入口。列表行附带公开
 * meta 与 terms 快照并随缓存条目一起保存，命中零 SQL；缩略图 URL 也随行进快照，
 * 因此依赖表含 wnd_attachments，不按本次筛选收窄。浏览量按约定不列入依赖表，
 * 缓存里的 total_views 短暂滞后可接受。详情页主键形态走 Posts::get() 的主键行级缓存，
 * 与代码内其他按主键读文章共享缓存，不叠加列表这一层查询缓存。
 */
final class ContentResolver {
	/**
	 * 列表缓存条目附带 meta / terms / 缩略图 URL 快照，依赖表必须恒含 postmeta、
	 * term 三表与 wnd_attachments：这些表写入后快照过期，不能按本次筛选收窄。
	 * wnd_analyses 刻意不列入：浏览量短暂滞后可接受，列入会让列表缓存频繁失效。
	 *
	 * @var array<int, string>
	 */
	private const CACHE_TABLES = array( 'posts', 'postmeta', 'term_relationships', 'term_taxonomy', 'terms', 'wnd_attachments' );

	private readonly Posts $posts;

	private readonly Terms $terms;

	private readonly PostDataLoader $loader;

	/** 列表查询按需创建的缓存实例，单条查询不持有。 */
	private ?QueryCache $queryCache = null;

	/** 是否预览非公开内容；由页面路由按请求设置一次，本类每请求一个实例。 */
	private bool $preview = false;

	/**
	 * 从 $GLOBALS['wpdb'] 取当前域名的连接，与查询类保持一致。
	 */
	public function __construct() {
		$this->posts  = new Posts();
		$this->terms  = new Terms();
		$this->loader = new PostDataLoader();
	}

	/**
	 * 设置本次请求是否预览非公开内容；页面路由在分发前调用一次。
	 *
	 * @param bool $preview 是否预览
	 * @return void 无返回值
	 */
	public function setPreview( bool $preview ): void {
		$this->preview = $preview;
	}

	/**
	 * 按 post_type 与已经主题声明校验过的标识查一篇内容。
	 *
	 * 主键形态按主键取整行，post_name 形态按 post_type + post_name 取整行，
	 * 分别复用 Posts 的两组行级缓存；状态在取到行后核对，公开状态增减不影响命中。
	 * 预览模式放宽状态与类型过滤：原文类型段 + revision 的 ID 命中待审副本，
	 * 权限由调用方用 canReadPost() 对象级裁决，本方法只负责取行。
	 *
	 * @param string $postType URL 第一段对应的内容类型，用于限定 post_type 并核对命中行归属
	 * @param array{param: string, field: string, value: int|string} $ident 路由解析出的定位字段与值，field 为 ID 时按主键读行以复用主键缓存
	 * @return ?array<string, mixed> 供 PageRouter 做对象级鉴权并交给详情模板的文章行；未命中返回 null，由路由转 404
	 */
	public function getPost( string $postType, array $ident ): ?array {
		if ( $ident['field'] === 'ID' ) {
			$post = $this->posts->get( (int) $ident['value'] );
		} else {
			$post = $this->posts->find(
				array(
					$ident['field'] => $ident['value'],
					'post_type'     => $this->allowedPostTypes( $postType ),
				)
			);
		}

		if ( $post === null ) {
			return null;
		}

		if ( ! $this->isVisiblePost( $postType, $post ) ) {
			return null;
		}

		return $post;
	}

	/**
	 * 核对文章是否属于当前详情页类型且处于可见状态。
	 *
	 * @param string $postType 当前详情页声明的内容类型，用于核对命中行的 post_type
	 * @param array<string, mixed> $post 从 Posts 取到的文章行，用于核对类型与非预览时的公开状态
	 * @return bool 是否允许作为详情页结果；false 时 getPost() / getPage() 返回 null 并由路由转 404
	 */
	private function isVisiblePost( string $postType, array $post ): bool {
		if ( ! in_array( (string) ( $post['post_type'] ?? '' ), $this->allowedPostTypes( $postType ), true ) ) {
			return false;
		}

		if ( $this->preview ) {
			return true;
		}

		return in_array( (string) ( $post['post_status'] ?? '' ), PostQueryPermission::publicStatuses(), true );
	}

	/**
	 * 详情页允许的文章类型，预览时额外放行待审副本。
	 *
	 * @param string $postType 当前详情页声明的内容类型，预览时额外加入 revision 以命中待审副本
	 * @return array<int, string> 查询 post_type 时允许的类型集合，用于限定读行条件与命中行核对
	 */
	private function allowedPostTypes( string $postType ): array {
		if ( $this->preview ) {
			return array( $postType, 'revision' );
		}

		return array( $postType );
	}

	/**
	 * 按 post_name 查单段页面，按 post_type + post_name 读行级缓存；
	 * 状态在取到行后核对，公开状态增减不影响缓存命中。
	 * 预览模式额外按 revision 的 post_name 命中待审副本。
	 *
	 * @param string $slug 单段路径的 post_name，与 post_type = page 组成行级缓存身份键
	 * @return ?array<string, mixed> 供 PageRouter 做对象级鉴权并交给详情模板的页面行；未命中返回 null，由路由转 404
	 */
	public function getPage( string $slug ): ?array {
		$types = $this->preview ? array( 'page', 'revision' ) : array( 'page' );

		foreach ( $types as $postType ) {
			$post = $this->posts->find(
				array(
					'post_name' => $slug,
					'post_type' => $postType,
				)
			);

			if ( $post === null || ! $this->isVisiblePost( $postType, $post ) ) {
				continue;
			}

			return $post;
		}

		return null;
	}

	/**
	 * 按 taxonomy 与 slug 查分类项。
	 *
	 * @param string $taxonomy 分类法名
	 * @param string $slug 分类项别名
	 * @return ?array<string, mixed> 命中的 term 行；未命中返回 null
	 */
	public function getTerm( string $taxonomy, string $slug ): ?array {
		return $this->terms->getBySlug( $taxonomy, $slug );
	}

	/**
	 * 查分类项下公开的文章列表；复用 posts 查询类的 tax_query 与分页。
	 *
	 * 每行附带公开 meta、terms 与缩略图 / 浏览量快照，缓存命中时这些关联数据随结果
	 * 一起返回，不再执行查询；首页、归档与公开列表接口按各自的入口名与参数隔离缓存。
	 *
	 * @param array<string, mixed> $term getTerm() 返回的分类项行
	 * @param array<int, string> $postTypes 该 taxonomy 在主题中关联的文章类型
	 * @param int $perPage 每页条数，由主题 config.php 的 per_page.archive 提供
	 * @param int $paged 当前页码，由路由从查询串解析
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool} 文章行与是否有下一页
	 */
	public function getPostsForTerm( array $term, array $postTypes, int $perPage, int $paged = 1 ): array {
		$args = array(
			'post_type'      => $postTypes,
			'post_status'    => PostQueryPermission::publicStatuses(),
			'tax_query'      => array(
				array(
					'taxonomy' => (string) $term['taxonomy'],
					'field'    => 'term_id',
					'terms'    => array( (int) $term['term_id'] ),
				),
			),
			'posts_per_page' => $perPage + 1,
			'offset'         => ( $paged - 1 ) * $perPage,
			'omit_content'   => true,
		);

		return $this->getPosts( 'postsForTerm', $args, $perPage );
	}

	/**
	 * 取首页最新的公开文章；列表不取正文，附带 meta、terms 与缩略图 / 浏览量快照，缓存策略与归档一致。
	 *
	 * @param array<int, string> $postTypes 主题配置的首页文章类型
	 * @param int $perPage 条数，由主题 config.php 的 per_page.home 提供
	 * @param int $paged 当前页码，由路由从查询串解析
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool} 文章行与是否有下一页
	 */
	public function getPostsForHome( array $postTypes, int $perPage, int $paged = 1 ): array {
		$args = array(
			'post_type'      => $postTypes,
			'post_status'    => PostQueryPermission::publicStatuses(),
			'posts_per_page' => $perPage + 1,
			'offset'         => ( $paged - 1 ) * $perPage,
			'omit_content'   => true,
		);

		return $this->getPosts( 'postsForHome', $args, $perPage );
	}

	/**
	 * 列表缓存的统一入口：先跑 pre_query 拿最终参数，用它算键并执行查询。
	 *
	 * 键与查询共用 resolveArgs() 的返回值，钩子改写（含读取请求状态的改写）进键；
	 * method 只用于隔离归档与首页入口，不参与查询。缓存条目含 attach 后的 meta /
	 * terms 与缩略图快照，命中时零 SQL 直接返回，依赖表由 CACHE_TABLES 恒声明。
	 *
	 * @param string $method 入口名，区分归档与首页
	 * @param array<string, mixed> $args 查询参数
	 * @param int $perPage 本页条数
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool} 文章行与是否有下一页
	 */
	private function getPosts( string $method, array $args, int $perPage ): array {
		$query     = new PostsQuery();
		$resolved  = $query->resolveArgs( $args );
		$cacheArgs = array(
			'method' => $method,
			'args'   => $resolved,
		);

		$entry = $this->getQueryCache()->getOrLoad(
			static::CACHE_TABLES,
			static::class,
			$cacheArgs,
			null,
			fn (): array => $this->pageWithData( $query, $resolved, $perPage )
		);

		return $entry;
	}

	/**
	 * 跑一次查询并按本页条数裁剪，再给本页行挂上公开 meta / terms 与缩略图 / 浏览量快照。
	 *
	 * queryResolved() 已把结果的 meta / term / 附件 / 统计预热进 ObjectCache（持久化层
	 * 与请求内 L1），attach 与补字段直接命中缓存、不重复查库；快照随缓存条目一起保存，
	 * 命中时零 SQL 直接返回。
	 *
	 * @param PostsQuery $query 已解析参数的查询实例
	 * @param array<string, mixed> $resolved resolveArgs() 返回的最终参数
	 * @param int $perPage 本页条数
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool} 带快照的本页结果
	 */
	private function pageWithData( PostsQuery $query, array $resolved, int $perPage ): array {
		$page          = $this->page( $query->queryResolved( $resolved ), $perPage );
		$page['items'] = $query->attachRelatedData( $page['items'] );

		return $page;
	}

	/**
	 * 按需创建查询缓存实例：只有列表查询需要，不在装配期创建。
	 * @return QueryCache 当前实例使用的查询缓存
	 */
	private function getQueryCache(): QueryCache {
		return $this->queryCache ??= new QueryCache();
	}

	/**
	 * 多取一条判断是否有下一页，再还原成本页条数。
	 * @param array<int, array<string, mixed>> $rows 多取一条的查询结果
	 * @param int $perPage 本页条数
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool} 本页文章行与是否有下一页
	 */
	private function page( array $rows, int $perPage ): array {
		$hasMore = count( $rows ) > $perPage;

		if ( $hasMore ) {
			array_pop( $rows );
		}

		return array(
			'items'    => $rows,
			'has_more' => $hasMore,
		);
	}

	/**
	 * 取文章的公开 meta，供详情页展示附加字段。
	 *
	 * 公开范围由 wkr_posts_public_meta 决定，值已经过 WP 语义反序列化。
	 *
	 * @param int $postId 文章 ID
	 * @return array<string, array<int, mixed>> meta_key => 值列表，无公开项时为空数组
	 */
	public function getMetaForPost( int $postId ): array {
		return $this->loader->getMeta( $postId );
	}

	/**
	 * 取文章所属分类，只保留主题已声明的 taxonomy；复用 posts 查询的 term 读取。
	 *
	 * @param int $postId 文章 ID
	 * @param array<int, string> $taxonomies 主题声明的分类法列表
	 * @return array<int, array<string, mixed>> 每个 term 均带 taxonomy 字段，供模板生成链接
	 */
	public function getTermsForPost( int $postId, array $taxonomies ): array {
		$terms = array();

		foreach ( $this->loader->getTerms( $postId ) as $taxonomy => $rows ) {
			if ( ! in_array( $taxonomy, $taxonomies, true ) ) {
				continue;
			}

			foreach ( $rows as $term ) {
				$term['taxonomy'] = $taxonomy;
				$terms[]          = $term;
			}
		}

		return $terms;
	}
}
