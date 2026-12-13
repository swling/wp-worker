<?php
declare( strict_types=1 );

namespace App\Frontend;

use App\Cache\QueryCache;
use App\DB\Table\Posts;
use App\DB\Table\Terms;
use App\DB\Query\PostDataLoader;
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
 * 表写入递增的代际键与接口侧相同，不需要单独的前端失效入口。详情页单条查询
 * 一次主键读取比两次 Redis 往返更快，沿用原有路径，不进缓存。
 */
final class ContentResolver {
	/**
	 * 列表查询依赖的表，与公开列表接口共用代际。
	 *
	 * @var array<int, string>
	 */
	private const CACHE_TABLES = array( 'posts', 'postmeta', 'term_relationships', 'term_taxonomy', 'terms' );

	private readonly Posts $posts;

	private readonly Terms $terms;

	private readonly PostDataLoader $loader;

	/** 列表查询按需创建的缓存实例，单条查询不持有。 */
	private ?QueryCache $queryCache = null;

	/**
	 * 从 $GLOBALS['wpdb'] 取当前域名的连接，与查询类保持一致。
	 */
	public function __construct() {
		$this->posts  = new Posts();
		$this->terms  = new Terms();
		$this->loader = new PostDataLoader();
	}

	/**
	 * 按 post_type 与已经主题声明校验过的标识查一篇公开内容。
	 *
	 * @param string $postType 内容类型
	 * @param array{param: string, field: string, value: int|string} $ident Permalink::resolve() 的结果
	 * @return ?array<string, mixed> 命中的 post 行；未命中返回 null
	 */
	public function post( string $postType, array $ident ): ?array {
		$where = array(
			$ident['field'] => $ident['value'],
			'post_type'     => $postType,
			'post_status'   => PostQueryPermission::publicStatuses(),
		);

		return $this->posts->find( $where );
	}

	/**
	 * 按 post_name 查根目录页面，可在主题声明的多个根类型中匹配一篇公开内容。
	 * 多个根类型用了同一个 slug 时按发布日期倒序取最新一篇，避免结果依赖数据库返回顺序。
	 *
	 * @param array<int, string> $postTypes 主题声明为根目录的内容类型
	 * @param string $slug URL 中的 post_name
	 * @return ?array<string, mixed> 命中的 post 行；未命中返回 null
	 */
	public function rootPost( array $postTypes, string $slug ): ?array {
		if ( $postTypes === array() ) {
			return null;
		}

		return $this->posts->find(
			array(
				'post_name'   => $slug,
				'post_type'   => $postTypes,
				'post_status' => PostQueryPermission::publicStatuses(),
				'ORDER'       => array( 'post_date' => 'DESC' ),
			)
		);
	}

	/**
	 * 按 taxonomy 与 slug 查分类项。
	 *
	 * @param string $taxonomy 分类法名
	 * @param string $slug 分类项别名
	 * @return ?array<string, mixed> 命中的 term 行；未命中返回 null
	 */
	public function term( string $taxonomy, string $slug ): ?array {
		return $this->terms->getBySlug( $taxonomy, $slug );
	}

	/**
	 * 查分类项下公开的文章列表；复用 posts 查询类的 tax_query 与分页。
	 *
	 * 缓存命中时直接返回结果，不再执行查询与 meta / term 预取；
	 * 首页、归档与公开列表接口按各自的入口名与参数隔离缓存。
	 *
	 * @param array<string, mixed> $term term() 返回的分类项行
	 * @param array<int, string> $postTypes 该 taxonomy 在主题中关联的文章类型
	 * @param int $perPage 每页条数，由主题 config.php 的 per_page.archive 提供
	 * @param int $paged 当前页码，由路由从查询串解析
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool} 文章行与是否有下一页
	 */
	public function postsForTerm( array $term, array $postTypes, int $perPage, int $paged = 1 ): array {
		$queryArgs = array(
			'method'     => 'postsForTerm',
			'term_id'    => (int) $term['term_id'],
			'taxonomy'   => (string) $term['taxonomy'],
			'post_types' => $postTypes,
			'per_page'   => $perPage,
			'paged'      => $paged,
		);

		return $this->queryCache()->getOrLoad(
			static::CACHE_TABLES,
			static::class,
			$queryArgs,
			null,
			fn (): array => $this->loadPostsForTerm( $term, $postTypes, $perPage, $paged )
		);
	}

	/**
	 * 未命中缓存时执行一次分类列表查询。
	 *
	 * @param array<string, mixed> $term term() 返回的分类项行
	 * @param array<int, string> $postTypes 该 taxonomy 在主题中关联的文章类型
	 * @param int $perPage 每页条数
	 * @param int $paged 当前页码
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool} 文章行与是否有下一页
	 */
	private function loadPostsForTerm( array $term, array $postTypes, int $perPage, int $paged ): array {
		$query = new PostsQuery();
		$rows  = $query->query(
			array(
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
			)
		);

		return $this->page( $rows, $perPage );
	}

	/**
	 * 取首页最新的公开文章；列表不取正文，缓存策略与归档一致。
	 *
	 * @param array<int, string> $postTypes 主题配置的首页文章类型
	 * @param int $perPage 条数，由主题 config.php 的 per_page.home 提供
	 * @param int $paged 当前页码，由路由从查询串解析
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool} 文章行与是否有下一页
	 */
	public function postsForHome( array $postTypes, int $perPage, int $paged = 1 ): array {
		$queryArgs = array(
			'method'     => 'postsForHome',
			'post_types' => $postTypes,
			'per_page'   => $perPage,
			'paged'      => $paged,
		);

		return $this->queryCache()->getOrLoad(
			static::CACHE_TABLES,
			static::class,
			$queryArgs,
			null,
			fn (): array => $this->loadPostsForHome( $postTypes, $perPage, $paged )
		);
	}

	/**
	 * 未命中缓存时执行一次首页列表查询。
	 *
	 * @param array<int, string> $postTypes 主题配置的首页文章类型
	 * @param int $perPage 每页条数
	 * @param int $paged 当前页码
	 * @return array{items: array<int, array<string, mixed>>, has_more: bool} 文章行与是否有下一页
	 */
	private function loadPostsForHome( array $postTypes, int $perPage, int $paged ): array {
		$query = new PostsQuery();
		$rows  = $query->query(
			array(
				'post_type'      => $postTypes,
				'post_status'    => PostQueryPermission::publicStatuses(),
				'posts_per_page' => $perPage + 1,
				'offset'         => ( $paged - 1 ) * $perPage,
				'omit_content'   => true,
			)
		);

		return $this->page( $rows, $perPage );
	}

	/**
	 * 按需创建查询缓存实例：只有列表查询需要，不在装配期创建。
	 * @return QueryCache 当前实例使用的查询缓存
	 */
	private function queryCache(): QueryCache {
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
	public function metaForPost( int $postId ): array {
		return $this->loader->meta( $postId );
	}

	/**
	 * 取文章所属分类，只保留主题已声明的 taxonomy；复用 posts 查询的 term 读取。
	 *
	 * @param int $postId 文章 ID
	 * @param array<int, string> $taxonomies 主题声明的分类法列表
	 * @return array<int, array<string, mixed>> 每个 term 均带 taxonomy 字段，供模板生成链接
	 */
	public function termsForPost( int $postId, array $taxonomies ): array {
		$terms = array();

		foreach ( $this->loader->terms( $postId ) as $taxonomy => $rows ) {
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
