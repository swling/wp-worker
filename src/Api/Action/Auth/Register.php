<?php
declare( strict_types=1 );

namespace App\Api\Action\Auth;

use App\Api\ActionApi;
use App\Auth\RegistrationPolicy;
use App\Auth\Token;
use App\Http\Request;
use App\Service\UserService;
use App\Verification\AuthCode;
use App\Verification\AuthCodePolicy;

/**
 * POST /api/action/auth/register
 *
 * 匿名注册：{ device_type, user_email 或 phone, user_login?, display_name?, password,
 * password_confirmation, auth_code }。
 * 对齐插件 Wnd_Reg：只做字段解析与事务编排，准入与字段校验由 RegistrationPolicy / UserService / AuthCode 承担。
 */
final class Register extends ActionApi {
	protected int $rateLimitMax    = 5;
	protected int $rateLimitWindow = 60;

	/** @var string 设备通道，email 或 phone */
	private string $channel = '';

	/** @var string 提交的邮箱 */
	private string $email = '';

	/** @var string 提交的手机号 */
	private string $phone = '';

	/** @var string 用户提交的验证码 */
	private string $code = '';

	/** @var string 明文密码 */
	private string $password = '';

	/** @var string 二次确认密码 */
	private string $confirmation = '';

	/** @var bool 是否勾选注册协议 */
	private bool $agreement = false;

	/** @var string 请求提交的用户名 */
	private string $userLogin = '';

	/** @var string 显示名 */
	private string $displayName = '';

	/**
	 * 校验当前请求是否允许发起注册。
	 * @param Request $request 当前请求
	 * @return void 已登录或注册关闭抛 403
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		RegistrationPolicy::checkRegistrationAccess( $this->currentUser );
	}

	/**
	 * 解析注册字段；只做赋值，不查库、不校验业务规则。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$this->channel      = (string) $request->getBody( 'device_type' );
		$this->email        = (string) $request->getBody( 'user_email' );
		$this->phone        = (string) $request->getBody( 'phone' );
		$this->code         = trim( (string) $request->getBody( 'auth_code' ) );
		$this->password     = (string) $request->getBody( 'password' );
		$this->confirmation = (string) $request->getBody( 'password_confirmation' );
		$this->agreement    = (bool) $request->getBody( 'agreement' );
		$this->userLogin    = trim( (string) $request->getBody( 'user_login' ) );
		$this->displayName  = trim( (string) $request->getBody( 'display_name' ) );
	}

	/**
	 * 编排注册字段校验、验码、建号与自动登录令牌签发。
	 * @return array<string, mixed> 新用户 ID
	 */
	#[\Override]
	protected function execute(): array {
		$device = $this->channel === AuthCodePolicy::PHONE ? $this->phone : $this->email;

		$login = RegistrationPolicy::resolveUsername( $this->userLogin );
		UserService::checkNewPassword( $this->password, $this->confirmation );
		RegistrationPolicy::checkAgreement( $this->agreement );
		UserService::checkLoginAvailable( $login );

		$authCode = $this->verifyRegistrationCode( $device );
		$userId   = $this->createUser( $login, $authCode->getDevice(), $authCode );
		Token::setCookieToken( Token::signToken( $userId ) );

		return array( 'ID' => $userId );
	}

	/**
	 * 以 register 场景校验验证码，返回已验证实例供建号后绑定设备。
	 * @param string $device 提交的设备地址
	 * @return AuthCode 已通过校验的验证码实例
	 */
	private function verifyRegistrationCode( string $device ): AuthCode {
		$authCode = AuthCode::getInstance( $this->channel, $device );
		$authCode->setScenario( 'register' );
		$authCode->setCode( $this->code );
		$authCode->verify();

		return $authCode;
	}

	/**
	 * 创建账号并把已验码设备绑定到新用户。
	 * @param string   $login    最终登录名
	 * @param string   $device   归一化后的设备地址
	 * @param AuthCode $authCode 已通过校验的验证码实例
	 * @return int 新用户 ID
	 */
	private function createUser( string $login, string $device, AuthCode $authCode ): int {
		$email       = $this->channel === AuthCodePolicy::EMAIL ? $device : '';
		$displayName = $this->displayName === '' ? $login : $this->displayName;

		$userId = ( new UserService() )->create(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'display_name' => $displayName,
				'password'     => $this->password,
				'role'         => 'author',
			)
		);
		$authCode->bindUser( $userId );

		return $userId;
	}
}
