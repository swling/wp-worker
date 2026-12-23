<?php
declare( strict_types=1 );

namespace App\Getway;

use App\Getway\CloudClientFactory;
use App\Service\ServiceException;
use Exception;
use function __;
use function get_option;
use function wkr_get_config;

/**
 * 邮件发送网关：复用插件的阿里云 DM 配置（option wnd 的 aliyun_dm_account 与 accesskey），
 * 与插件接管 wp_mail 的实现同口径；签名由 App\Cloud\CloudClientAliyun 统一处理。
 */
final class MailGetway {
	/**
	 * 是否已具备发信配置。
	 * @return bool 发信地址与阿里云密钥齐全返回 true
	 */
	public function isConfigured(): bool {
		$config = wkr_get_config();

		return trim( (string) ( $config['aliyun_dm_account'] ?? '' ) ) !== ''
			&& CloudClientFactory::hasCredentials( 'Aliyun', 'DM' );
	}

	/**
	 * 发送一封邮件（阿里云 DM SingleSendMail）。
	 *
	 * @param string $to      收件人邮箱
	 * @param string $subject 邮件主题
	 * @param string $message 邮件正文
	 * @return void 无返回值，未配置或发送失败抛 ServiceException
	 */
	public function sendEmail( string $to, string $subject, string $message ): void {
		if ( ! $this->isConfigured() ) {
			throw new ServiceException( 'email_not_configured', __( 'Email delivery is not configured', 'wkr' ) );
		}

		$config = wkr_get_config();
		$client = CloudClientFactory::create( 'Aliyun', 'DM' );

		$apiParams = array(
			'RegionId'       => 'cn-hangzhou',
			'Action'         => 'SingleSendMail',
			'Version'        => '2015-11-23',
			'AccountName'    => trim( (string) ( $config['aliyun_dm_account'] ?? '' ) ),
			'AddressType'    => 1,
			'ReplyToAddress' => 'true',
			'FromAlias'      => (string) get_option( 'blogname', 'Site' ),
			'Subject'        => $subject,
			'ToAddress'      => $to,
			'HtmlBody'       => $message,
		);

		try {
			$client->request( 'https://dm.aliyuncs.com', array( 'body' => $apiParams ) );
		} catch ( ServiceException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			throw new ServiceException( 'email_send_failed', __( 'Failed to send email', 'wkr' ) );
		}
	}
}
