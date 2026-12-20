<?php
declare( strict_types=1 );

namespace App\Api\Action\Post;

use App\Http\HttpException;
use App\Http\Request;
use App\Permission\PostPermissionController;
use App\Schema\PostStatuses;
use App\Service\PostService;
use App\Service\PostWriteData;
use function __;

/**
 * POST /api/action/post/update-status
 *
 * 只改 post_status 的单点动作，作为审核流转的入口：不触碰正文、meta 与 term。
 * 请求体沿用 post 分区 { post: { ID, post_status } }；权限在 checkAccess 阶段由 PPC 按
 * 内容类型裁决，execute 只转交 PostService 改状态。删除仍走 post/delete。
 */
final class UpdateStatus extends ActionApiPost {
	// 状态更新按 IP 限流防刷；部署可用 wkr_rate_limit_params 按类名调整。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;

	/** @var int 目标文章 ID */
	private int $id = 0;

	/** @var string 目标状态 */
	private string $status = '';

	/**
	 * 权限在框架的权限阶段裁决：先挡匿名，再按原文内容类型判对象级编辑权与发布门槛。
	 * 原文在这里装载一次并记为属性，execute 只按校验结果写库。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，鉴权失败抛 401 / 403
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		$input = $this->readInput( $request );

		PostPermissionController::requireAuthenticated();
		$this->loadPost( $input['id'] );
		$ppc = $this->getPermissionController( (string) $this->post['post_type'] );
		$ppc->guardRevisionFuture( $this->post, $input['post_status'] );
		$ppc->checkStatusUpdate( $this->post, $input['post_status'] );
	}

	/**
	 * 解析并校验 ID 与状态，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段不合法抛 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$input        = $this->readInput( $request );
		$this->id     = $input['id'];
		$this->status = $input['post_status'];
	}

	/**
	 * 读取并校验 ID 与状态：权限阶段先挡字段错，避免不存在的 ID 把 422 抢成 400。
	 *
	 * @param Request $request 当前请求
	 * @return array{id: int, post_status: string} 校验后的输入
	 */
	private function readInput( Request $request ): array {
		$postFields = $this->parsePartitions( $request )['post'];
		$id         = $this->getPostId( $postFields );

		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'post' => __( 'post.ID is required', 'wkr' ) ) );
		}

		$status = $this->getTextField( $postFields, 'post_status' );
		if ( ! PostStatuses::has( $status ) || ! in_array( $status, PostStatuses::getWritableNames(), true ) ) {
			throw HttpException::validationError( array( 'post_status' => __( 'Invalid post status', 'wkr' ) ) );
		}

		return array( 'id' => $id, 'post_status' => $status );
	}

	/**
	 * 更新文章状态。
	 * @return array<string, mixed> 文章 ID 与状态
	 */
	#[\Override]
	protected function execute(): array {
		$service = new PostService();
		if ( in_array( $this->status, PostStatuses::getPublicationNames(), true ) && (string) $this->post['post_type'] === 'revision' ) {
			$sourceId = $service->restoreRevision( $this->id, $this->status );

			return array( 'ID' => $sourceId, 'post_status' => $this->status );
		}

		$service->update( $this->id, PostWriteData::createFromFields( array( 'post_status' => $this->status ) ), $this->post );

		return array( 'ID' => $this->id, 'post_status' => $this->status );
	}
}
