<?php
declare( strict_types=1 );

namespace App\Api;

use App\Auth\Auth;
use App\Http\Request;

/**
 * 投稿用户动作基类。
 *
 * 参考 wnd-frontend 的 Wnd_Action_User：与管理员动作类型彼此独立。
 */
abstract class UserActionApi extends ActionApi {
	/**
	 * 把根基类权限钩子转交给用户专属校验方法。
	 */
	#[\Override]
	final protected function checkAccess( Request $request ): void {
		$this->checkUserAccess( $request );
	}

	/**
	 * 用户权限校验：默认要求已登录，子类可覆盖以追加更细的限制。
	 * @param Request $request 当前请求
	 * @return void 无返回值，未登录抛 401
	 */
	protected function checkUserAccess( Request $request ): void {
		Auth::requireUser( $request, $this->database );
	}
}
