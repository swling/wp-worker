<?php
declare( strict_types=1 );

namespace App\Api;

use App\Auth\Auth;
use App\Http\Request;

/**
 * 管理员动作基类。
 *
 * 参考 wnd-frontend 的 Wnd_Action_Admin：管理员与投稿用户走各自的基类，
 * 不在同一个类里用 if 分流权限。
 */
abstract class AdminActionApi extends ActionApi {
	/**
	 * 把根基类权限钩子转交给管理员专属校验方法。
	 */
	#[\Override]
	final protected function checkAccess( Request $request ): void {
		$this->checkAdminAccess( $request );
	}

	/**
	 * 管理员权限校验：默认要求 administrator 角色，子类可覆盖。
	 * @param Request $request 当前请求
	 * @return void 无返回值，非管理员抛 403
	 */
	protected function checkAdminAccess( Request $request ): void {
		Auth::requireAdministrator( $request, $this->database );
	}
}
