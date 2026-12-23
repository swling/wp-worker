<?php
declare( strict_types=1 );

namespace App\Api\Action\Auth;

use App\Api\ActionApi;
use App\Auth\DeviceBinding;
use App\Http\Request;
use App\Service\UserService;
use App\Verification\AuthCode;

/**
 * POST /api/action/auth/reset-password
 *
 * 通过邮箱或手机验证码重置密码：{ device_type, device, auth_code, password, password_confirmation }。
 * 只做字段解析与事务编排，密码校验归 UserService、目标账号定位归 DeviceBinding、
 * 权威设备验码归 AuthCode，对齐插件 Wnd_Reset_Password 的安全约束。
 */
final class ResetPassword extends ActionApi {
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;

	/** @var string 设备通道，email 或 phone */
	private string $channel = '';

	/** @var string 提交的设备地址 */
	private string $device = '';

	/** @var string 用户提交的验证码 */
	private string $code = '';

	/** @var string 新密码 */
	private string $password = '';

	/** @var string 二次确认密码 */
	private string $confirmation = '';

	/**
	 * 解析设备、验证码与新密码字段；只做赋值，不查库。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$this->channel      = (string) $request->getBody( 'device_type' );
		$this->device       = (string) $request->getBody( 'device' );
		$this->code         = trim( (string) $request->getBody( 'auth_code' ) );
		$this->password     = (string) $request->getBody( 'password' );
		$this->confirmation = (string) $request->getBody( 'password_confirmation' );
	}

	/**
	 * 校验新密码、按权威设备验码并写入目标用户。
	 * @return array<string, mixed> 目标用户 ID
	 */
	#[\Override]
	protected function execute(): array {
		UserService::checkNewPassword( $this->password, $this->confirmation );
		$authCode = AuthCode::getInstance( $this->channel, $this->device );
		$target   = DeviceBinding::requireUserByDevice( $this->channel, $authCode->getDevice() );
		$authCode->setScenario( 'reset_password' );
		$authCode->setCode( $this->code );
		$authCode->verify();

		$userId = (int) $target['ID'];
		( new UserService() )->update( $userId, array( 'password' => $this->password ) );

		return array( 'ID' => $userId );
	}
}
