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

	/** @var string 登录名：用户名、邮箱或手机号 */
	private string $username = '';

	/** @var string 明文密码，仅用于本次校验 */
	private string $password = '';

	/**
	 * 解析登录凭据并校验非空，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，凭据缺失抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$login    = $request->getBody( 'username' );
		$password = $request->getBody( 'password' );

		if ( $login === null || $login === '' || $password === null || $password === '' ) {
			throw HttpException::badRequest( 'invalid_credentials_input', 'username 与 password 不能为空' );
		}

		$this->username = (string) $login;
		$this->password = (string) $password;
	}

	/**
	 * 用属性中的凭据换取令牌。
	 * @return array<string, mixed> 令牌
	 */
	#[\Override]
	protected function execute(): array {
		$token = Auth::login( $this->username, $this->password );

		if ( $token === null ) {
			throw HttpException::unauthorized( 'invalid_credentials', '用户名或密码错误' );
		}

		Token::setCookieToken( $token );

		return array( 'token' => $token );
	}
}
