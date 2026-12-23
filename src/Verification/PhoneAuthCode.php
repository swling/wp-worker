<?php
declare( strict_types=1 );

namespace App\Verification;

use App\Getway\SmsGetway;
use App\Verification\AuthCode;
use App\Verification\AuthCodePolicy;

/**
 * 手机验证码投递子类：对齐插件 Wnd_Auth_Code_Phone，
 * 固化手机通道、600 秒有效期与场景短信模板，投递走 SmsGetway。
 */
final class PhoneAuthCode extends AuthCode {
	/**
	 * 把验证码投递到当前手机号。
	 * @param string $code 本次验证码
	 * @return void 无返回值，未配置或投递失败抛 ServiceException
	 */
	#[\Override]
	protected function sendCode( string $code ): void {
		( new SmsGetway() )->sendSms(
			$this->getDevice(),
			$code,
			AuthCodePolicy::getSmsTemplate( $this->getScenario() )
		);
	}
}
