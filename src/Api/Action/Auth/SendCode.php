<?php
declare( strict_types=1 );

namespace App\Api\Action\Auth;

use App\Api\ActionApi;
use App\Http\Request;
use App\Service\ServiceException;
use App\Verification\AuthCode;

/**
 * POST /api/action/auth/send-code
 *
 * 四种验证场景共用的验证码发送接口：{ type, device_type, device }。
 * 对齐插件 Wnd_Send_Auth_Code：parseData 解析请求字段为属性，execute 构造验证码事务并转交发送。
 */
final class SendCode extends ActionApi {
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;

	/** @var string 验证场景，register / reset_password / bind / verify */
	private string $scenario = '';

	/** @var string 设备通道，email 或 phone */
	private string $channel = '';

	/** @var string 提交的设备地址 */
	private string $device = '';

	/**
	 * 解析场景、通道与设备地址。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$this->scenario = (string) $request->getBody( 'type' );
		$this->channel  = (string) $request->getBody( 'device_type' );
		$this->device   = (string) $request->getBody( 'device' );
	}

	/**
	 * 生成、投递并保存验证码。
	 * @return array<string, mixed> 发送结果
	 */
	#[\Override]
	protected function execute(): array {
		try {
			$authCode = AuthCode::getInstance( $this->channel, $this->device );
			$authCode->setScenario( $this->scenario );
			if ( $this->currentUser !== null ) {
				$authCode->setCurrentUserId( $this->currentUser->id );
			}
			$authCode->send();
		} catch ( ServiceException $e ) {
			$this->throwServiceError( $e );
		}

		return array( 'sent' => true );
	}
}
