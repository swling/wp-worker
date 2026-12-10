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
use App\Schema\PostTypes;
use App\Service\PostService;
use function apply_filters;
use function __;
use function maybe_unserialize;

/**
 * GET /api/query/post/edit?id=1&post_type=post
 *
 * 获取 Post 编辑数据（对齐 wnd-frontend 的 Wnd_Get_Post_Edit）：
 * 带 id 校验对象级 edit_post 后返回该文数据；不带 id 则取当前用户的可复用自动草稿
 * （Wnd_Post::get_draft 三级策略，见 PostService::getDraft()），附件上传即可归属到该 post ID，
 * 正式保存时由 insert 写动作落最终状态。未登录一律 401（匿名无法归属草稿）。
 *
 * 返回 post（主表行）、terms（已选 term，按分类法）、term_options（各分类法候选 term 的
 * 层级树）、meta（键到值，同键多行为数组）。缩略图 / 附件 URL / 页面模板依赖尚未实现的
 * 媒体层与模板系统，暂不输出；结果经 wkr_get_post_edit filter 供部署追加。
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
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		Auth::requireUser( $request, $this->database );

		$id = $request->queryString( 'id' );

		if ( $id !== null && $id !== '' ) {
			if ( ! ctype_digit( $id ) || (int) $id < 1 ) {
				throw HttpException::badRequest( 'invalid_post_id', __( 'post id must be a positive integer', 'wkr' ) );
			}

			return array( 'id' => (int) $id );
		}

		$type = (string) ( $request->queryString( 'post_type' ) ?? '' );

		if ( $type === '' ) {
			$type = 'post';
		}

		return array( 'id' => 0, 'post_type' => $type );
	}

	/**
	 * 装载入口：带 id 走对象级可编辑校验；不带 id 经门禁发放当前用户的 auto-draft。
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query( array $input ): array {
		$id = (int) $input['id'];

		if ( $id <= 0 ) {
			$id = $this->loadDraft( (string) $input['post_type'] );
		} else {
			$this->guardEditable( $id );
		}

		return $this->editContext( $id );
	}

	/**
	 * 取当前用户的可复用草稿：先过 HTTP 侧门禁——wkr_can_insert_post 部署裁决
	 * （status=0 时带 msg 抛 403）与 wkr_allowed_post_types 类型白名单（不含则 400），
	 * 通过后转交 PostService::getDraft() 执行三级草稿策略。
	 * @param string $postType 请求指定类型，缺省 post
	 * @return int 草稿文章 ID
	 */
	private function loadDraft( string $postType ): int {
		$verdict = (array) apply_filters(
			'wkr_can_insert_post',
			array( 'status' => 1, 'msg' => '' ),
			array( 'post_type' => $postType, 'post_status' => 'auto-draft' ),
			0
		);

		if ( (int) ( $verdict['status'] ?? 1 ) === 0 ) {
			$message = (string) ( $verdict['msg'] ?? __( 'Insert not allowed', 'wkr' ) );

			throw HttpException::forbidden( 'insert_denied', $message );
		}

		$types = (array) apply_filters( 'wkr_allowed_post_types', array( 'post', 'page' ) );

		if ( ! in_array( $postType, $types, true ) ) {
			throw HttpException::badRequest( 'invalid_post_type', sprintf( __( 'Invalid post type: %s', 'wkr' ), $postType ) );
		}

		$user = Auth::getCurrentUser();

		return ( new PostService() )->getDraft( $user->id, $postType );
	}

	/**
	 * 对象级可编辑校验：不存在 404，无 edit_post 权限 403。
	 * @param int $postId 文章 ID
	 * @return void 无返回值，不可编辑抛异常
	 */
	private function guardEditable( int $postId ): void {
		$post = ( new Posts() )->get( $postId );

		if ( $post === null ) {
			throw HttpException::notFound( 'not_found', __( 'Post not found', 'wkr' ) );
		}

		$user = Auth::getCurrentUser();

		if ( ! $user->can( 'edit_post', (int) $post['post_author'] ) ) {
			throw HttpException::forbidden( 'forbidden', __( 'Not allowed to edit this post', 'wkr' ) );
		}
	}

	/**
	 * 组装编辑上下文，末尾挂 wkr_get_post_edit filter（acceptedArgs=2 再收文章 ID）供部署追加。
	 * @param int $postId 文章 ID
	 * @return array{post: array<string, mixed>, terms: array<string, array<int, array<string, mixed>>>, term_options: array<string, array<int, array<string, mixed>>>, meta: array<string, mixed>}
	 */
	private function editContext( int $postId ): array {
		$post = ( new Posts() )->get( $postId );

		if ( $post === null ) {
			throw HttpException::notFound( 'not_found', __( 'Post not found', 'wkr' ) );
		}

		$postType   = $this->contentTypeOf( $post );
		$taxonomies = PostTypes::getTaxonomiesFor( $postType );

		$data = array(
			'post'         => $post,
			'terms'        => $this->termsOf( $postId, $taxonomies ),
			'term_options' => $this->termOptions( $taxonomies ),
			'meta'         => $this->metaOf( $postId ),
		);

		return (array) apply_filters( 'wkr_get_post_edit', $data, $postId );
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
			$term     = $termsById[ (int) $row['term_id'] ] ?? array();

			$result[ $taxonomy ][ (int) $row['term_taxonomy_id'] ] = array(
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
			foreach ( $nodes as $termTaxonomyId => &$node ) {
				if ( $node['parent'] > 0 && isset( $nodes[ $node['parent'] ] ) ) {
					$nodes[ $node['parent'] ]['children'][] = &$node;
				}
			}
			unset( $node );

			$tree = array();
			foreach ( $nodes as $termTaxonomyId => $node ) {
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
