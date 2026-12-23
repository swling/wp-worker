<?php
declare( strict_types=1 );

namespace App\Api\Module\User;

use App\Api\ModuleApiVue;
use App\Auth\RegistrationPolicy;
use App\Http\HttpException;
use App\Http\Request;
use App\Verification\AuthCodePolicy;
use function __;

/**
 * 注册模块：GET /api/module/user/register-form，供登录框「注册」弹窗嵌入。
 *
 * 与插件 Wnd_Reg_Form / Wnd_User_Center 对齐：站点关闭注册、已登录或没有任何可用
 * 注册通道时拒绝访问；可用通道、默认通道、用户名字段均由 config 下发，模板不执行 PHP。
 */
final class RegisterForm extends ModuleApiVue {
	/**
	 * 仅匿名且站点开启注册且存在可用通道时可读。
	 * @param Request $request 当前请求
	 * @return void 无返回值，已登录或注册关闭抛 403
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( $this->currentUser !== null ) {
			throw HttpException::forbidden( 'already_logged_in', __( 'Already logged in', 'wkr' ) );
		}
		if ( ! RegistrationPolicy::isRegistrationOpen() ) {
			throw HttpException::forbidden( 'registration_closed', __( 'Registration is closed', 'wkr' ) );
		}
	}

	/**
	 * 下发可用通道、用户名开关、发码间隔与文案。
	 * @return array<string, mixed> 前端初始化数据
	 */
	#[\Override]
	protected function buildModuleData(): array {
		$channels      = RegistrationPolicy::getRegistrationChannels();
		$channel       = RegistrationPolicy::getDefaultChannel();
		if ( ! in_array( $channel, $channels, true ) ) {
			$channel = $channels[0];
		}

		return array(
			'channels'       => $channels,
			'defaultChannel' => $channel,
			'allowUsername'  => RegistrationPolicy::allowsCustomUsername(),
			'agreementUrl'   => RegistrationPolicy::getAgreementUrl(),
			'interval'       => AuthCodePolicy::getVerificationInterval(),
			'i18n'           => array(
				'agreement'       => __( 'I have read and agree to', 'wkr' ),
				'agreementName'   => __( 'Registration agreement', 'wkr' ),
				'title'           => __( 'Register', 'wkr' ),
				'email'           => __( 'Email', 'wkr' ),
				'phone'           => __( 'Phone', 'wkr' ),
				'code'            => __( 'Verification code', 'wkr' ),
				'sendCode'        => __( 'Send code', 'wkr' ),
				'username'        => __( 'Username', 'wkr' ),
				'name'            => __( 'Name', 'wkr' ),
				'password'        => __( 'Password', 'wkr' ),
				'confirmPassword' => __( 'Confirm password', 'wkr' ),
				'submit'          => __( 'Register', 'wkr' ),
				'submitting'      => __( 'Registering…', 'wkr' ),
				'success'         => __( 'Registered successfully', 'wkr' ),
				'show'            => __( 'Show password', 'wkr' ),
				'hide'            => __( 'Hide password', 'wkr' ),
				'close'           => __( 'Close', 'wkr' ),
			),
		);
	}
}
