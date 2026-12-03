<?php
declare( strict_types=1 );

namespace App\Api;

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
	final protected function checkAccess(): void {
		$this->checkUserAccess();
	}

	/**
	 * 用户权限校验由具体接口类实现，拒绝时抛 HttpException。
	 */
	abstract protected function checkUserAccess(): void;
}
