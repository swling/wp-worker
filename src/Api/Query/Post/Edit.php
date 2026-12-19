<?php
declare( strict_types=1 );

namespace App\Api\Query\Post;

use App\Api\QueryApi;
use App\Auth\Auth;
use App\DB\Table\PostMeta;
use App\DB\Table\Posts;
use App\DB\Table\TermRelationships;
use App\DB\Table\Terms;
use App\DB\Table\TermTaxonomy;
use App\Http\HttpException;
use App\Http\Request;
use App\Permission\PostPermissionController;
use App\Schema\PostTypes;
use App\Service\AttachmentService;
use App\Service\PostService;
use function apply_filters;
use function __;
use function maybe_unserialize;

/**
 * GET /api/query/post/edit?id=1&post_type=post
 *
 * 获取 Post 编辑数据（对齐 wnd-frontend 的 Wnd_Get_Post_Edit）：
 * 带 id 经 PPC 校验对象级 edit_post 后返回该文数据；不带 id 则取当前用户的可复用自动草稿
 * （Wnd_Post::get_draft 三级策略，见 PostService::getDraft()），附件上传即可归属到该 post ID，
 * 正式保存时由 insert 写动作落最终状态。未登录一律 401（匿名无法归属草稿）。
 *
 * 返回 post（主表行）、terms（已选 term，按分类法）、term_options（各分类法候选 term 的
 * 层级树）、meta（键到值，同键多行为数组），以及表单回填用的 thumbnail / file_id /
 * file_url（附件 ID 存于 post meta，URL 由附件门面经 wkr_attachment_url 钩子生成）。
 * 页面模板仍依赖模板系统，暂不输出；结果经 wkr_get_post_edit filter 供部署追加。
 *
 * 无 id 分支会创建或接管 auto-draft（写副作用），且结果依赖当前用户，禁用查询缓存。
 */
final class Edit extends QueryApi {
	// 装载接口无 id 分支会创建或接管 auto-draft，按 IP 限流防刷；部署可用 wkr_rate_limit_params 调整。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;

	/** 装载接口有写副作用且按当前用户区分，不走查询缓存。 */
	protected bool $cacheEnabled = false;

	/**
	 * 解析 ID 或内容类型，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，参数非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		Auth::requireUser( $request, $this->database );

		$id = $request->queryString( 'id' );

		if ( $id !== null && $id !== '' ) {
			if ( ! ctype_digit( $id ) || (int) $id < 1 ) {
				throw HttpException::badRequest( 'invalid_post_id', __( 'post id must be a positive integer', 'wkr' ) );
			}

			$this->queryArgs = array( 'id' => (int) $id );
			return;
		}

		$type = (string) ( $request->queryString( 'post_type' ) ?? '' );

		if ( $type === '' ) {
			$type = 'post';
		}

		$this->queryArgs = array( 'id' => 0, 'post_type' => $type );
	}

	/**
	 * 装载入口：带 id 走对象级可编辑校验；不带 id 经门禁发放当前用户的 auto-draft。
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query(): array {
		$id = (int) $this->queryArgs['id'];

		if ( $id <= 0 ) {
			$id = $this->loadDraft( (string) $this->queryArgs['post_type'] );
		} else {
			$this->guardEditable( $id );
		}

		return $this->editContext( $id );
	}

	/**
	 * 取当前用户的可复用草稿：先经 PPC 做部署写入裁决与类型校验，
	 * 通过后转交 PostService::getDraft() 执行三级草稿策略。
	 * @param string $postType 请求指定类型，缺省 post
	 * @return int 草稿文章 ID
	 */
	private function loadDraft( string $postType ): int {
		$ppc    = PostPermissionController::getInstance( $postType );
		$fields = array( 'post_type' => $postType, 'post_status' => 'auto-draft' );

		$ppc->guardCanInsert( $fields, 0 );
		$ppc->checkCreate( $fields );

		$user = Auth::getCurrentUser();

		return ( new PostService() )->getDraft( $user->id, $postType );
	}

	/**
	 * 对象级可编辑校验：不存在 404，权限交 PPC 按内容类型裁决。
	 * @param int $postId 文章 ID
	 * @return void 无返回值，不可编辑抛异常
	 */
	private function guardEditable( int $postId ): void {
		$post = ( new Posts() )->get( $postId );

		if ( $post === null ) {
			throw HttpException::notFound( 'not_found', __( 'Post not found', 'wkr' ) );
		}

		$ppc = PostPermissionController::getInstance( (string) $post['post_type'] );
		$ppc->checkEdit( $post );
	}

	/**
	 * 组装编辑上下文，末尾挂 wkr_get_post_edit filter（acceptedArgs=2 再收文章 ID）供部署追加。
	 * @param int $postId 文章 ID
	 * @return array{post: array<string, mixed>, thumbnail: string, file_id: int, file_url: string, terms: array<string, array<int, array<string, mixed>>>, term_options: array<string, array<int, array<string, mixed>>>, meta: array<string, mixed>}
	 */
	private function editContext( int $postId ): array {
		$post = ( new Posts() )->get( $postId );

		if ( $post === null ) {
			throw HttpException::notFound( 'not_found', __( 'Post not found', 'wkr' ) );
		}

		$postType   = $this->contentTypeOf( $post );
		$taxonomies = PostTypes::getTaxonomiesFor( $postType );
		$meta        = $this->metaOf( $postId );
		$thumbnailId = $this->metaId( $meta, '_thumbnail_id' );
		$fileId      = $this->metaId( $meta, 'file' );
		$thumbnail   = '';
		$fileUrl     = '';

		// 有附件 ID 才查附件表并走 URL 钩子，普通编辑不额外查询。
		if ( $thumbnailId > 0 || $fileId > 0 ) {
			$attachments = new AttachmentService();
			$thumbnail   = $attachments->getAttachmentUrl( $thumbnailId );
			$fileUrl     = $attachments->getAttachmentUrl( $fileId );
		}

		$data = array(
			'post'         => $post,
			'thumbnail'    => $thumbnail,
			'file_id'      => $fileId,
			'file_url'     => $fileUrl,
			'terms'        => $this->termsOf( $postId, $taxonomies ),
			'term_options' => $this->termOptions( $taxonomies ),
			'meta'         => $meta,
		);

		return (array) apply_filters( 'wkr_get_post_edit', $data, $postId );
	}

	/**
	 * 从 meta 映射里取附件 ID：同键多行时取第一行，非数字按未设置处理。
	 *
	 * @param array<string, mixed> $meta post meta 映射
	 * @param string               $key  附件 ID 所在的 meta 键
	 * @return int 附件 ID，0 表示未设置
	 */
	private function metaId( array $meta, string $key ): int {
		$value = $meta[ $key ] ?? 0;
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}

		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * 取文章的内容类型：revision 沿用原文的 post_type，避免编辑待审副本时丢失分类法与模板。
	 * @param array<string, mixed> $post 文章行
	 * @return string 内容类型
	 */
	private function contentTypeOf( array $post ): string {
		if ( (string) $post['post_type'] !== 'revision' ) {
			return (string) $post['post_type'];
		}

		$source = ( new Posts() )->get( (int) $post['post_parent'] );

		return $source === null ? 'revision' : (string) $source['post_type'];
	}

	/**
	 * 已选 term：taxonomy => term 列表（term_taxonomy_id / name / slug / parent），与 insert 的 term 分区对应。
	 * @param int                 $postId     文章 ID
	 * @param array<int, string>  $taxonomies 该 post_type 支持的分类法
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private function termsOf( int $postId, array $taxonomies ): array {
		$relations = ( new TermRelationships() )->select( array( 'object_id' => $postId ), array( 'term_taxonomy_id' ) );

		$result = array_fill_keys( $taxonomies, array() );

		if ( $relations === array() ) {
			return $result;
		}

		$ids     = array_values( array_map( static fn ( array $row ): int => (int) $row['term_taxonomy_id'], $relations ) );
		$taxRows = ( new TermTaxonomy() )->select( array( 'term_taxonomy_id' => $ids ), array( 'term_taxonomy_id', 'term_id', 'taxonomy', 'parent' ) );

		$termIds  = array_values( array_unique( array_map( static fn ( array $row ): int => (int) $row['term_id'], $taxRows ) ) );
		$termRows = ( new Terms() )->select( array( 'term_id' => $termIds ), array( 'term_id', 'name', 'slug' ) );

		$termsById = array();
		foreach ( $termRows as $row ) {
			$termsById[ (int) $row['term_id'] ] = $row;
		}

		foreach ( $taxRows as $row ) {
			$taxonomy = (string) $row['taxonomy'];

			if ( ! isset( $result[ $taxonomy ] ) ) {
				continue;
			}

			$term = $termsById[ (int) $row['term_id'] ] ?? array();

			$result[ $taxonomy ][] = array(
				'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
				'name'             => (string) ( $term['name'] ?? '' ),
				'slug'             => (string) ( $term['slug'] ?? '' ),
				'parent'           => (int) $row['parent'],
			);
		}

		return $result;
	}

	/**
	 * 候选 term 层级树：taxonomy => 树形 term 列表（children 嵌套，parent 0 或父项缺失时挂根层）。
	 * 建树用 term_id 作节点键：term_taxonomy.parent 存的是父项 term_id（WP 语义），
	 * 两个 ID 同空间才能正确挂载；节点内的 term_taxonomy_id 保留给前端作选中值。
	 * @param array<int, string> $taxonomies 分类法列表
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private function termOptions( array $taxonomies ): array {
		$result = array_fill_keys( $taxonomies, array() );

		if ( $taxonomies === array() ) {
			return $result;
		}

		$relations = ( new TermTaxonomy() )->select(
			array( 'taxonomy' => $taxonomies ),
			array( 'term_taxonomy_id', 'term_id', 'taxonomy', 'parent' )
		);

		if ( $relations === array() ) {
			return $result;
		}

		$termIds  = array_values( array_unique( array_map( static fn ( array $row ): int => (int) $row['term_id'], $relations ) ) );
		$termRows = ( new Terms() )->select( array( 'term_id' => $termIds ), array( 'term_id', 'name', 'slug' ) );

		$termsById = array();
		foreach ( $termRows as $row ) {
			$termsById[ (int) $row['term_id'] ] = $row;
		}

		foreach ( $relations as $row ) {
			$taxonomy = (string) $row['taxonomy'];
			$termId   = (int) $row['term_id'];
			$term     = $termsById[ $termId ] ?? array();

			$result[ $taxonomy ][ $termId ] = array(
				'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
				'name'             => (string) ( $term['name'] ?? '' ),
				'slug'             => (string) ( $term['slug'] ?? '' ),
				'parent'           => (int) $row['parent'],
				'children'         => array(),
			);
		}

		// 构建层级树：子项挂到父项的 children；parent=0 或父项缺失时留在根层。
		// 先完整挂载再筛根层，不删除节点，保证祖父-父-子链式层级不受遍历顺序影响。
		foreach ( $result as $taxonomy => $nodes ) {
			foreach ( $nodes as &$node ) {
				if ( $node['parent'] > 0 && isset( $nodes[ $node['parent'] ] ) ) {
					$nodes[ $node['parent'] ]['children'][] = &$node;
				}
			}
			unset( $node );

			$tree = array();
			foreach ( $nodes as $node ) {
				if ( $node['parent'] === 0 || ! isset( $nodes[ $node['parent'] ] ) ) {
					$tree[] = $node;
				}
			}

			$result[ $taxonomy ] = $tree;
		}

		return $result;
	}

	/**
	 * 读取文章全部 meta：键到值映射；同键多行时值为数组，值经 maybe_unserialize 还原。
	 * @param int $postId 文章 ID
	 * @return array<string, mixed>
	 */
	private function metaOf( int $postId ): array {
		$rows = ( new PostMeta() )->select( array( 'post_id' => $postId ), array( 'meta_key', 'meta_value' ) );

		$values = array();
		foreach ( $rows as $row ) {
			$values[ (string) $row['meta_key'] ][] = maybe_unserialize( $row['meta_value'] );
		}

		$meta = array();
		foreach ( $values as $key => $list ) {
			$meta[ $key ] = count( $list ) === 1 ? $list[0] : $list;
		}

		return $meta;
	}
}
