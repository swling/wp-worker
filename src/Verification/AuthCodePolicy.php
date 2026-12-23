<?php
declare( strict_types=1 );

namespace App\Verification;

use App\Auth\Auth;
use App\Service\ServiceException;
use function __;
use function wkr_get_config;

/**
 * 验证码策略：只负责读取验证通道准入与验证码相关配置，
 * 对应插件 Wnd_Auth_Code（时效、间隔、复用）、Wnd_Reg_Form / Wnd_Validator（通道准入与模板）。
 *
 * 注册开关、用户名与协议等注册资料策略见 App\Auth\RegistrationPolicy。
 * 本类不依赖 RegistrationPolicy，依赖方向为 RegistrationPolicy → AuthCodePolicy。
 */
final class AuthCodePolicy {
	/** @var string 邮箱通道 */
	public const EMAIL = 'email';

	/** @var string 手机通道 */
	public const PHONE = 'phone';

	/** @var int 默认发码间隔（秒） */
	private const DEFAULT_INTERVAL = 60;

	/** @var int 重复发送时沿用同一验证码的窗口（秒），对齐插件 Wnd_Auth_Code::check_send() */
	private const REUSE_TIME = 300;

	/** @var int 邮箱验证码有效期（秒），对齐 Wnd_Auth_Code_Email */
	private const EMAIL_CODE_VALID_TIME = 3600;

	/** @var int 手机验证码有效期（秒），对齐 Wnd_Auth_Code_Phone */
	private const PHONE_CODE_VALID_TIME = 600;

	/**
	 * 判断指定场景是否允许使用该验证通道。
	 * @param string $scenario register / reset_password / bind / verify
	 * @param string $channel  email 或 phone
	 * @return bool 允许返回 true
	 */
	public static function isChannelAllowed( string $scenario, string $channel ): bool {
		if ( $channel === static::PHONE ) {
			return static::isPhoneEnabled();
		}
		if ( $channel === static::EMAIL ) {
			return $scenario === 'register' ? static::isEmailRegistrationAllowed() : true;
		}

		return false;
	}

	/**
	 * 校验指定场景是否允许使用该验证通道。
	 * @param string $scenario register / reset_password / bind / verify
	 * @param string $channel  email 或 phone
	 * @return void 不允许抛 403
	 */
	public static function checkChannelAllowed( string $scenario, string $channel ): void {
		if ( ! static::isChannelAllowed( $scenario, $channel ) ) {
			throw new ServiceException( 'channel_disabled', __( 'Verification channel is disabled', 'wkr' ), 403 );
		}
	}

	/**
	 * 归一化并校验请求提交的设备地址，作为全服务唯一的设备格式口径。
	 * 与插件 Wnd_Identity::from_device() / Wnd_Send_Auth_Code::check() 对齐。
	 * @param string $channel email 或 phone
	 * @param string $device  提交的邮箱地址或手机号
	 * @return string 归一化后的设备地址
	 */
	public static function normalizeDevice( string $channel, string $device ): string {
		if ( $channel !== static::EMAIL && $channel !== static::PHONE ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'device_type' => __( 'Unsupported device type', 'wkr' ) ) );
		}

		$device = trim( $device );
		$valid  = false;
		if ( $channel === static::EMAIL ) {
			$device = strtolower( $device );
			$valid  = filter_var( $device, FILTER_VALIDATE_EMAIL ) !== false;
		} else {
			$valid = Auth::isMobile( $device );
		}
		if ( ! $valid ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'device' => __( 'Invalid device address', 'wkr' ) ) );
		}

		return $device;
	}

	/**
	 * 是否允许邮箱注册，对应 disable_email_reg。
	 * @return bool disable_email_reg 非 1 时允许
	 */
	public static function isEmailRegistrationAllowed(): bool {
		$config = wkr_get_config();

		return (int) ( $config['disable_email_reg'] ?? 0 ) !== 1;
	}

	/**
	 * 是否启用短信验证通道，对应 enable_sms。
	 * @return bool enable_sms 为 1 时启用
	 */
	public static function isPhoneEnabled(): bool {
		$config = wkr_get_config();

		return (int) ( $config['enable_sms'] ?? 0 ) === 1;
	}

	/**
	 * 读取短信模板 ID：注册走 sms_template_r，其余走 sms_template_v。
	 * @param string $scenario register / reset_password / bind / verify
	 * @return string 模板 ID，未配置返回空串
	 */
	public static function getSmsTemplate( string $scenario ): string {
		$config = wkr_get_config();
		$key    = $scenario === 'register' ? 'sms_template_r' : 'sms_template_v';

		return trim( (string) ( $config[ $key ] ?? '' ) );
	}

	/**
	 * 读取重复发送时沿用同一验证码的窗口（秒）。
	 * @return int 复用窗口秒数
	 */
	public static function getReuseTime(): int {
		return static::REUSE_TIME;
	}

	/**
	 * 读取指定通道的验证码有效期（秒）。
	 * @param string $channel email 或 phone
	 * @return int 有效期秒数
	 */
	public static function getCodeValidTime( string $channel ): int {
		return $channel === static::PHONE ? static::PHONE_CODE_VALID_TIME : static::EMAIL_CODE_VALID_TIME;
	}

	/**
	 * 短信模板中的验证码有效分钟数，与手机验证码有效期一致。
	 * @return int 有效分钟数
	 */
	public static function getSmsValidMinutes(): int {
		return intdiv( static::PHONE_CODE_VALID_TIME, 60 );
	}

	/**
	 * 读取验证码发送间隔，缺省 60 秒。
	 * @return int 发送间隔秒数
	 */
	public static function getVerificationInterval(): int {
		$config   = wkr_get_config();
		$interval = (int) ( $config['min_verification_interval'] ?? 0 );

		return $interval > 0 ? $interval : static::DEFAULT_INTERVAL;
	}
}
