<?php
declare( strict_types=1 );

namespace App\Api\Action\Auth;

use App\Api\ActionApi;
use App\Auth\Token;
use App\Auth\Auth;
use App\Http\HttpException;
use App\Http\Request;

/**
 * POST /api/action/auth/login
 *
 * 用 WordPress 用户表中的用户名、邮箱或手机号 + 密码换取签名令牌。
 * 手机号按 wnd_auths 的 phone 绑定反查用户；密码校验支持 phpass / WP 6.8+ bcrypt / 普通 bcrypt。
 */
final class Login extends ActionApi {
	// 登录是暴力破解的主要目标，限流阈值写在接口自身，不进全局配置。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$login    = $request->body( 'username' );
		$password = $request->body( 'password' );

		if ( $login === null || $login === '' || $password === null || $password === '' ) {
			throw HttpException::badRequest( 'invalid_credentials_input', 'username 与 password 不能为空' );
		}

		return array(
			'username' => $login,
			'password' => $password,
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		$token = Auth::login(
			(string) $input['username'],
			(string) $input['password']
		);

		if ( $token === null ) {
			throw HttpException::unauthorized( 'invalid_credentials', '用户名或密码错误' );
		}

		Token::setCookieToken( $token );

		return array( 'token' => $token );
	}
}
