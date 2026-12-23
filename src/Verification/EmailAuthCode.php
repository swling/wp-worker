<?php
declare( strict_types=1 );

namespace App\Verification;

use App\Getway\MailGetway;
use App\Verification\AuthCode;
use function __;

/**
 * 邮箱验证码投递子类：对齐插件 Wnd_Auth_Code_Email，
 * 固化邮箱通道、3600 秒有效期与邮件文案，投递走 MailGetway。
 */
final class EmailAuthCode extends AuthCode {
	/**
	 * 把验证码投递到当前邮箱。
	 * @param string $code 本次验证码
	 * @return void 无返回值，未配置或投递失败抛 ServiceException
	 */
	#[\Override]
	protected function sendCode( string $code ): void {
		( new MailGetway() )->sendEmail(
			$this->getDevice(),
			__( 'Verification code', 'wkr' ),
			__( 'Your verification code is', 'wkr' ) . ' ' . $code . '. ' . __( 'Do not share it with anyone.', 'wkr' )
		);
	}
}
