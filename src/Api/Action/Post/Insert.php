<?php
declare( strict_types=1 );

namespace App\Api\Action\Post;

use App\Auth\Auth;
use App\DB\Table\Posts;
use App\Http\HttpException;
use App\Http\Request;
use App\Service\PostService;
use function __;

/**
 * POST /api/action/post/insert
 *
 * 新增或更新文章的统一写动作（对齐 Wnd_Insert_Post）：请求体带 post.ID 即更新，否则新建。
 * validate 阶段解析分区、判校验与类型/发布/可写性（不读库）；execute 阶段更新时读作者做
 * 对象级 edit_post 判断，再转交 PostService 一并写入正文、meta 与 term。
 */
final class Insert extends PostActionApi {
	// 匿名投稿可直接触发写库，按 IP 限流防刷；部署可用 wkr_rate_limit_params 按类名调整。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$this->resolveUser( $request );

		$partitions = $this->parsePartitions( $request );
		$post       = $partitions['post'];
		$id         = $this->postIdFrom( $post );

		$this->guardCanInsert( $post, $id );

		$result = $id <= 0 ? $this->validateCreate( $post ) : $this->validateUpdate( $post, $id );
		$result['meta'] = $partitions['meta'];
		$result['term'] = $partitions['term'];

		return $result;
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		$id          = (int) $input['id'];
		$serviceData = $this->toServiceInput( $input );

		if ( $id <= 0 ) {
			return array( 'ID' => ( new PostService() )->create( $serviceData ) );
		}

		// 编辑态只读一次文章行：作者归属判断与 Service 更新共用同一份 existing，避免重复查询。
		$post = ( new Posts() )->get( $id );

		if ( $post === null ) {
			throw HttpException::notFound( 'not_found', __( 'Post not found', 'wkr' ) );
		}

		if ( ! $this->getCurrentUser()->can( 'edit_post', (int) $post['post_author'] ) ) {
			throw HttpException::forbidden( 'forbidden', __( 'Not allowed to edit this post', 'wkr' ) );
		}

		( new PostService() )->update( $id, $serviceData, $post );

		return array( 'ID' => $id );
	}

	/**
	 * 新建校验：标题必填、类型白名单、作者取当前用户（匿名投稿为 0）、发布态由过滤器裁决。
	 * @param array<string, mixed> $post post 分区
	 * @return array<string, mixed>
	 */
	private function validateCreate( array $post ): array {
		$title = $this->textField( $post, 'post_title' );
		if ( $title === '' ) {
			throw HttpException::validationError( array( 'post_title' => __( 'post_title is required', 'wkr' ) ) );
		}

		$type = $this->textField( $post, 'post_type' );
		$type = $type !== '' ? $type : 'post';
		$this->guardTypeAllowed( $type );

		$post['post_title']  = $title;
		$post['post_type']   = $type;
		$post['post_status'] = $this->resolveStatus( $post, 0 );
		$user = Auth::getCurrentUser();

		$post['post_author'] = $user !== null ? $user->id : 0;

		return array( 'id' => 0, 'post' => $post );
	}

	/**
	 * 更新校验：发布态由过滤器裁决；post_type 一旦创建不可变，剔除请求传入值。
	 * @param array<string, mixed> $post post 分区
	 * @param int $id 文章 ID
	 * @return array<string, mixed>
	 */
	private function validateUpdate( array $post, int $id ): array {
		$post['post_status'] = $this->resolveStatus( $post, $id );
		unset( $post['post_type'] );

		return array( 'id' => $id, 'post' => $post );
	}

	/**
	 * 把分区拼成 Service 期望的输入：post 字段平铺，meta 与 term 分别落到 meta、terms 键。
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function toServiceInput( array $input ): array {
		$data = (array) $input['post'];

		if ( is_array( $input['meta'] ) && $input['meta'] !== array() ) {
			$data['meta'] = $input['meta'];
		}
		if ( is_array( $input['term'] ) && $input['term'] !== array() ) {
			$data['terms'] = $input['term'];
		}

		return $data;
	}
}
