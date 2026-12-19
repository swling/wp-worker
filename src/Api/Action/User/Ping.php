<?php
declare( strict_types=1 );

namespace App\Api\Action\User;

use App\Api\ActionApiUser;
use App\Auth\Auth;
use App\Http\Request;

/**
 * POST /api/action/user/ping
 *
 * 演示用户动作基类：checkAccess 要求登录，execute 读取当前用户身份。
 */
final class Ping extends ActionApiUser {
	/**
	 * 无业务字段，无需解析。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		unset( $request );
	}

	/**
	 * 返回当前用户身份。
	 * @return array<string, mixed> 用户身份
	 */
	#[\Override]
	protected function execute(): array {
		// 权限钩子已校验登录态，这里只读取已解析的身份，不重复鉴权。
		$user = Auth::getCurrentUser();

		return array(
			'pong'   => true,
			'userId' => $user?->id,
			'roles'  => $user?->roles ?? array(),
		);
	}
}
