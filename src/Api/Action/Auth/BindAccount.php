<?php
declare( strict_types=1 );

namespace App\Api\Action\Auth;

use App\Api\ActionApi;
use App\Auth\DeviceBinding;
use App\Http\HttpException;
use App\Http\Request;
use App\Verification\AuthCode;
use function __;

/**
 * POST /api/action/auth/bind-account
 *
 * 已登录用户绑定或更换绑定邮箱 / 手机：{ device_type, device, auth_code, password? }。
 * 首次绑定免当前密码，换绑须校验当前密码；对齐插件 Wnd_Bind_Account。
 */
final class BindAccount extends ActionApi {
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;

	/** @var int 当前登录用户 ID */
	private int $currentUserId = 0;

	/** @var string 设备通道，email 或 phone */
	private string $channel = '';

	/** @var string 提交的新设备地址 */
	private string $device = '';

	/** @var string 用户提交的验证码 */
	private string $code = '';

	/** @var string 用户提交的现有密码 */
	private string $password = '';

	/**
	 * 校验绑定接口仅限登录用户访问。
	 * @param Request $request 当前请求
	 * @return void 未登录抛 401
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( $this->currentUser === null ) {
			throw HttpException::unauthorized( 'unauthorized', __( 'Login required', 'wkr' ) );
		}
	}

	/**
	 * 解析绑定字段；只做赋值，不查库。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$this->currentUserId = $this->currentUser->id;
		$this->channel       = (string) $request->getBody( 'device_type' );
		$this->device        = (string) $request->getBody( 'device' );
		$this->code          = trim( (string) $request->getBody( 'auth_code' ) );
		$this->password      = (string) $request->getBody( 'password' );
	}

	/**
	 * 校验当前密码与新设备验证码，写入绑定。
	 * @return array<string, mixed> 绑定结果
	 */
	#[\Override]
	protected function execute(): array {
		$authCode = AuthCode::getInstance( $this->channel, $this->device );
		$device   = $authCode->getDevice();
		DeviceBinding::checkPasswordForBinding( $this->currentUserId, $this->channel, $this->password );
		$authCode->setScenario( 'bind' );
		$authCode->setCurrentUserId( $this->currentUserId );
		$authCode->setCode( $this->code );
		$authCode->verify();
		DeviceBinding::bind( $this->currentUserId, $this->channel, $device );

		return array( 'bound' => true );
	}
}
