<?php
declare( strict_types=1 );

namespace App\Api\Action\Post;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\PostService;
use function is_user_logged_in;
use function __;

/**
 * POST /api/action/post/status
 *
 * 只改 post_status 的单点动作，作为审核流转的入口：不触碰正文、meta 与 term。
 * 请求体沿用 post 分区 { post: { ID, post_status } }；对象级 edit_post 按作者归属裁决，
 * 发布态额外要求 publish_posts，避免投稿用户绕过待审直接发布。删除仍走 post/delete。
 */
final class Status extends PostActionApi {
	/** 允许写入的状态白名单；auto-draft 是内部草稿态，删除是独立动作，都不在此列。 */
	private const STATES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	// 状态更新按 IP 限流防刷；部署可用 wkr_rate_limit_params 按类名调整。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$postFields = $this->parsePartitions( $request )['post'];
		$id         = $this->postIdFrom( $postFields );

		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'post' => __( 'post.ID is required', 'wkr' ) ) );
		}

		$status = $this->textField( $postFields, 'post_status' );
		if ( ! in_array( $status, static::STATES, true ) ) {
			throw HttpException::validationError( array( 'post_status' => __( 'Invalid post status', 'wkr' ) ) );
		}

		return array( 'id' => $id, 'post_status' => $status );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		$id     = (int) $input['id'];
		$status = (string) $input['post_status'];
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', __( 'Login required', 'wkr' ) );
		}
		$this->loadPost( $id );

		if ( ! $this->currentUser->can( 'edit_post', (int) $this->post['post_author'] ) ) {
			throw HttpException::forbidden( 'forbidden', __( 'Not allowed to edit this post', 'wkr' ) );
		}

		if ( in_array( $status, static::PUBLIC_STATES, true ) && ! $this->currentUser->can( 'publish_posts' ) ) {
			throw HttpException::forbidden( 'publish_denied', __( 'Publish capability required', 'wkr' ) );
		}

		$service = new PostService();
		if ( $status === 'publish' && (string) $this->post['post_type'] === 'revision' ) {
			$sourceId = $service->restoreRevision( $id, $status );

			return array( 'ID' => $sourceId, 'post_status' => $status );
		}

		$service->update( $id, array( 'post_status' => $status ), $this->post );

		return array( 'ID' => $id, 'post_status' => $status );
	}
}
