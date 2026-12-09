<?php
declare( strict_types=1 );

namespace App\Api\Action\User;

use App\Api\UserActionApi;
use App\Auth\Auth;
use App\Http\Request;

/**
 * POST /api/action/user/ping
 *
 * 演示用户动作基类：checkAccess 要求登录，execute 读取当前用户身份。
 */
final class Ping extends UserActionApi {
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		return array();
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		// 权限钩子已校验登录态，这里只读取已解析的身份，不重复鉴权。
		$user = Auth::getCurrentUser();

		return array(
			'pong'   => true,
			'userId' => $user?->id,
			'roles'  => $user?->roles ?? array(),
		);
	}
}
