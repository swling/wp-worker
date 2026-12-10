<?php
declare( strict_types=1 );

namespace App\Api\Action\Post;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\PostService;
use function __;

/**
 * POST /api/action/post/delete
 *
 * 删除文章：请求体带 post.ID，读到作者后做对象级 delete_post 判断，无权限 403、不存在 404；
 * 实际删除及其 meta、term 关联清理由 PostService 完成。
 */
final class Delete extends PostActionApi {
	// 删除动作按 IP 限流防刷；部署可用 wkr_rate_limit_params 按类名调整。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$this->resolveUser( $request );

		$partitions = $this->parsePartitions( $request );
		$id         = $this->postIdFrom( $partitions['post'] );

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
		$id       = (int) $input['id'];
		$authorId = $this->existingAuthorId( $id );

		if ( ! $this->getCurrentUser()->can( 'delete_post', $authorId ) ) {
			throw HttpException::forbidden( 'forbidden', __( 'Not allowed to delete this post', 'wkr' ) );
		}

		( new PostService() )->delete( $id );

		return array( 'ID' => $id );
	}
}
