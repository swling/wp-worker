<?php
declare( strict_types=1 );

namespace App\Api\Action\Post;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\PostService;
use function is_user_logged_in;
use function __;

/**
 * POST /api/action/post/delete
 *
 * 删除文章：权限在框架的 checkAccess 阶段裁决，execute 只做写入。
 * 请求体带 post.ID：无效 ID 400、他人内容 403；缺 ID 由 validate 抛 422。
 * 实际删除及其 meta、term 关联清理由 PostService 完成。
 */
final class Delete extends PostActionApi {
	// 删除动作按 IP 限流防刷；部署可用 wkr_rate_limit_params 按类名调整。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;
	/**
	 * 对象级删除权限：读到作者后用 delete_post 判断，未登录 401、无效 ID 400、他人内容 403。
	 * ID 缺失时不在此处拦截，留给 validate 抛 422，保持错误契约不变。
	 * @param Request $request 当前请求
	 * @return void 无返回值，鉴权失败抛 400 / 401 / 403
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		$id = $this->postIdFrom( $this->parsePartitions( $request )['post'] );
		if ( $id <= 0 ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', __( 'Login required', 'wkr' ) );
		}
		$this->loadPost( $id );
		if ( ! $this->currentUser->can( 'delete_post', (int) $this->post['post_author'] ) ) {
			throw HttpException::forbidden( 'forbidden', __( 'Not allowed to delete this post', 'wkr' ) );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$id = $this->postIdFrom( $this->parsePartitions( $request )['post'] );

		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'post' => __( 'post.ID is required', 'wkr' ) ) );
		}

		return array( 'id' => $id );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		$id = (int) $input['id'];
		( new PostService() )->delete( $id );

		return array( 'ID' => $id );
	}
}
