<?php
declare( strict_types=1 );

namespace App\Getway;

use App\Getway\CloudClientFactory;
use App\Service\ServiceException;
use App\Verification\AuthCodePolicy;
use Exception;
use function __;
use function wkr_get_config;

/**
 * 短信发送网关：按 plugin option wnd 的 sms_sp 复用阿里云 / 腾讯云短信配置，
 * 与 wnd-frontend 的 Wnd_Sms 同口径；签名与请求由 App\Cloud 下的签名客户端统一处理。
 * 未配置服务商、签名或模板时直接报错，不静默吞掉验证码短信。
 */
final class SmsGetway {
	/**
	 * 是否已具备指定模板的短信发送配置。
	 * @param string $template 短信模板 ID
	 * @return bool 配置齐全返回 true
	 */
	public function isConfigured( string $template ): bool {
		$config   = wkr_get_config();
		$provider = trim( (string) ( $config['sms_sp'] ?? '' ) );
		if ( $provider !== 'Aliyun' && $provider !== 'Qcloud' ) {
			return false;
		}
		if ( ! CloudClientFactory::hasCredentials( $provider, 'sms' ) ) {
			return false;
		}
		if ( trim( (string) ( $config['sms_sign'] ?? '' ) ) === '' || $template === '' ) {
			return false;
		}

		return $provider !== 'Qcloud' || trim( (string) ( $config['sms_appid'] ?? '' ) ) !== '';
	}

	/**
	 * 发送一条验证码短信。
	 *
	 * @param string $phone    中国大陆手机号
	 * @param string $code     验证码
	 * @param string $template 短信模板 ID
	 * @return void 无返回值，未配置或发送失败抛 ServiceException
	 */
	public function sendSms( string $phone, string $code, string $template ): void {
		if ( ! $this->isConfigured( $template ) ) {
			throw new ServiceException( 'sms_not_configured', __( 'SMS delivery is not configured', 'wkr' ) );
		}

		$config   = wkr_get_config();
		$provider = trim( (string) ( $config['sms_sp'] ?? '' ) );
		if ( $provider === 'Aliyun' ) {
			$this->sendAliyun( $phone, $code, $template );
			return;
		}

		$this->sendQcloud( $phone, $code, $template );
	}

	/**
	 * 阿里云 SendSms：仅组装业务参数，公共参数与 RPC 签名由 CloudClientAliyun 补齐。
	 * @param string $phone    手机号
	 * @param string $code     验证码
	 * @param string $template 模板 ID
	 * @return void 无返回值
	 */
	private function sendAliyun( string $phone, string $code, string $template ): void {
		$config    = wkr_get_config();
		$apiParams = array(
			'RegionId'      => 'cn-hangzhou',
			'Action'        => 'SendSms',
			'Version'       => '2017-05-25',
			'PhoneNumbers'  => $phone,
			'SignName'      => trim( (string) ( $config['sms_sign'] ?? '' ) ),
			'TemplateCode'  => $template,
			'TemplateParam' => json_encode( array( 'code' => $code ), JSON_UNESCAPED_UNICODE ),
		);

		try {
			CloudClientFactory::create( 'Aliyun', 'sms' )->request(
				'https://dysmsapi.aliyuncs.com',
				array( 'body' => $apiParams )
			);
		} catch ( ServiceException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			throw new ServiceException( 'sms_send_failed', __( 'Failed to send SMS', 'wkr' ) );
		}
	}

	/**
	 * 腾讯云 SendSms：仅组装业务参数，TC3 签名由 CloudClientQcloud 补齐。
	 * @param string $phone    手机号
	 * @param string $code     验证码
	 * @param string $template 模板 ID
	 * @return void 无返回值
	 */
	private function sendQcloud( string $phone, string $code, string $template ): void {
		$config   = wkr_get_config();
		$bodyData = array(
			'TemplateID'       => $template,
			'SmsSdkAppid'      => trim( (string) ( $config['sms_appid'] ?? '' ) ),
			'Sign'             => trim( (string) ( $config['sms_sign'] ?? '' ) ),
			'PhoneNumberSet'   => array( '+86' . $phone ),
			'TemplateParamSet' => array( $code, (string) AuthCodePolicy::getSmsValidMinutes() ),
		);

		try {
			$result = CloudClientFactory::create( 'Qcloud', 'sms' )->request(
				'https://sms.tencentcloudapi.com',
				array(
					'headers' => array(
						'Content-Type'  => 'application/json; charset=utf-8',
						'X-TC-Action'   => 'SendSms',
						'X-TC-Version'  => '2019-07-11',
					),
					'body'    => json_encode( $bodyData, JSON_UNESCAPED_UNICODE ),
				)
			);
		} catch ( ServiceException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			throw new ServiceException( 'sms_send_failed', __( 'Failed to send SMS', 'wkr' ) );
		}

		$sendStatus = (string) ( $result['Response']['SendStatusSet'][0]['Code'] ?? '' );
		if ( $sendStatus !== 'Ok' ) {
			throw new ServiceException( 'sms_send_failed', __( 'Failed to send SMS', 'wkr' ) );
		}
	}
}
