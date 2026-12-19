<?php
declare( strict_types=1 );

namespace App\Api\Action\Auth;

use App\Api\ActionApi;
use App\Auth\Token;
use App\Http\HttpException;
use App\Http\Request;

/**
 * POST /api/action/auth/logout
 *
 * 清除浏览器里的会话 cookie。令牌是无状态的，服务端不保存会话，
 * 因此登出只需让浏览器丢弃 cookie；调用方随后自行跳转登录页。
 */
final class Logout extends ActionApi {
	/**
	 * 清 cookie 前必须有有效令牌，避免跨站 POST 强制注销本站用户。
	 * @param Request $request 当前请求
	 * @return void 无返回值，令牌缺失或无效抛 401
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		$claims = Token::claimsFromRequest( $request );
		if ( $claims === null ) {
			throw HttpException::unauthorized( 'unauthorized', '请先登录' );
		}
	}

	/**
	 * 登出无业务字段，无需解析。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		unset( $request );
	}

	/**
	 * 清除会话 cookie。
	 * @return array<string, mixed> 登出结果
	 */
	#[\Override]
	protected function execute(): array {
		Token::clearCookie();

		return array( 'loggedOut' => true );
	}
}
