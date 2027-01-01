<?php
declare( strict_types=1 );

namespace App\Auth;

use App\Auth\AuthUser;
use App\SiteOptions;
use App\Service\ServiceException;
use App\Service\UserFields;
use App\Verification\AuthCodePolicy;
use function __;

/**
 * 注册资料与准入策略：只负责站点注册开关、注册资料字段校验与协议配置。
 *
 * 对应 wnd-frontend 的 Wnd_Reg_Form::check() 与 Wnd_Reg：
 *   - users_can_register 与可用通道共同决定站点是否开放注册；
 *   - disable_user_login = 1 注册时禁用用户名字段，由后端随机生成登录名；
 *   - agreement 为注册协议页面 ID。
 *
 * 通道准入、验证码时效与短信模板见 App\Verification\AuthCodePolicy，
 * 验证码流程见 App\Verification\AuthCode。
 */
final class RegistrationPolicy {
	/**
	 * 校验当前请求是否允许发起注册。
	 * @param ?AuthUser $currentUser 当前登录用户，匿名传 null
	 * @return void 已登录或注册关闭抛 403
	 */
	public static function checkRegistrationAccess( ?AuthUser $currentUser ): void {
		if ( $currentUser !== null ) {
			throw new ServiceException( 'already_logged_in', __( 'Already logged in', 'wkr' ), 403 );
		}
		if ( ! static::isRegistrationOpen() ) {
			throw new ServiceException( 'registration_closed', __( 'Registration is closed', 'wkr' ), 403 );
		}
	}

	/**
	 * 校验注册协议是否已勾选。
	 * @param bool $accepted 用户是否勾选协议
	 * @return void 未勾选抛 422
	 */
	public static function checkAgreement( bool $accepted ): void {
		if ( static::getAgreementUrl() !== '' && ! $accepted ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'agreement' => __( 'Agreement must be accepted', 'wkr' ) ) );
		}
	}

	/**
	 * 按站点配置校验或生成登录名，不含唯一性查重。
	 * @param string $username 请求提交的用户名
	 * @return string 最终登录名
	 */
	public static function resolveUsername( string $username ): string {
		if ( ! static::allowsCustomUsername() ) {
			// 关闭自定义用户名时直接生成随机登录名，提交值不进入清洗与校验，避免改变原有注册行为。
			return 'user_' . bin2hex( random_bytes( 4 ) );
		}
		// 自定义用户名先按落库口径清洗，保证这里的长度校验与查重针对最终写入 users.user_login 的值。
		$username = UserFields::sanitizeLogin( $username );
		if ( strlen( $username ) < 3 ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'user_login' => __( 'Username must be at least 3 characters', 'wkr' ) ) );
		}
		if ( is_numeric( $username ) ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'user_login' => __( 'Username cannot be numeric', 'wkr' ) ) );
		}

		return $username;
	}

	/**
	 * 站点是否开放注册：WordPress 开关与可用通道同时满足。
	 * @return bool 开放注册返回 true
	 */
	public static function isRegistrationOpen(): bool {
		return SiteOptions::isRegistrationEnabled() && static::getRegistrationChannels() !== array();
	}

	/**
	 * 注册协议页面链接；未配置协议页面返回空串。
	 * @return string 协议页面 URL 或空串
	 */
	public static function getAgreementUrl(): string {
		$pageId = SiteOptions::getAgreementPageId();

		return $pageId > 0 ? '/?page_id=' . $pageId : '';
	}

	/**
	 * 是否允许注册时自行设置用户名。
	 * @return bool disable_user_login 非 1 时允许
	 */
	public static function allowsCustomUsername(): bool {
		return SiteOptions::allowsCustomUsername();
	}

	/**
	 * 注册可用通道，按插件默认顺序（邮箱、手机）。
	 * @return array<int, string> 通道列表，空数组表示当前配置下无法注册
	 */
	public static function getRegistrationChannels(): array {
		return static::getChannelsForScenario( 'register' );
	}

	/**
	 * 找回密码可用通道：邮箱始终可用，手机随 enable_sms 开启。
	 * @return array<int, string> 通道列表
	 */
	public static function getResetPasswordChannels(): array {
		return static::getChannelsForScenario( 'reset_password' );
	}

	/**
	 * 默认通道，与 Wnd_Reg_Form / Wnd_User_Center 一致：开通短信时优先手机，否则邮箱。
	 * @return string email 或 phone
	 */
	public static function getDefaultChannel(): string {
		return AuthCodePolicy::isPhoneEnabled() ? AuthCodePolicy::PHONE : AuthCodePolicy::EMAIL;
	}

	/**
	 * 按场景列出可用通道。
	 * @param string $scenario register 或 reset_password
	 * @return array<int, string> 通道列表
	 */
	private static function getChannelsForScenario( string $scenario ): array {
		$channels = array();
		foreach ( array( AuthCodePolicy::EMAIL, AuthCodePolicy::PHONE ) as $channel ) {
			if ( AuthCodePolicy::isChannelAllowed( $scenario, $channel ) ) {
				$channels[] = $channel;
			}
		}

		return $channels;
	}
}
