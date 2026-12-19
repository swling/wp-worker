<?php
declare( strict_types=1 );

namespace App\Api\Action\Post;

use App\Http\HttpException;
use App\Http\Request;
use App\Permission\PostPermissionController;
use App\Service\PostService;
use function __;

/**
 * POST /api/action/post/delete
 *
 * 删除文章：权限在框架的 checkAccess 阶段交 PPC 裁决，execute 只做写入。
 * 请求体带 post.ID：无效 ID 400、他人内容 403；缺 ID 由 validate 抛 422。
 * 实际删除及其 meta、term 关联清理由 PostService 完成。
 */
final class Delete extends ActionApiPost {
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
		$id = $this->getPostId( $this->parsePartitions( $request )['post'] );
		if ( $id <= 0 ) {
			return;
		}

		// 匿名先挡在装载之前，避免按 ID 存在性区分响应；登录判断与内容类型无关。
		PostPermissionController::requireAuthenticated();
		$this->loadPost( $id );
		$ppc = $this->getPermissionController( (string) $this->post['post_type'] );
		$ppc->checkDelete( $this->post );
	}

	/** @var int 目标文章 ID */
	private int $id = 0;

	/**
	 * 解析并校验文章 ID，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，ID 非法抛 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$id = $this->getPostId( $this->parsePartitions( $request )['post'] );

		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'post' => __( 'post.ID is required', 'wkr' ) ) );
		}

		$this->id = $id;
	}

	/**
	 * 删除文章。
	 * @return array<string, mixed> 文章 ID
	 */
	#[\Override]
	protected function execute(): array {
		( new PostService() )->delete( $this->id );

		return array( 'ID' => $this->id );
	}
}
