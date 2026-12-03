<?php
declare( strict_types=1 );

namespace App\Api;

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
	final protected function checkAccess(): void {
		$this->checkAdminAccess();
	}

	/**
	 * 管理员权限校验由具体接口类实现，拒绝时抛 HttpException。
	 */
	abstract protected function checkAdminAccess(): void;
}
