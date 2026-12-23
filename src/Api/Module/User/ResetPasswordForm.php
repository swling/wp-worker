<?php
declare( strict_types=1 );

namespace App\Api\Module\User;

use App\Api\ModuleApiVue;
use App\Auth\DeviceBinding;
use App\Auth\RegistrationPolicy;
use App\Verification\AuthCodePolicy;

/**
 * 重置密码模块：GET /api/module/user/reset-password-form，供账户表单弹窗嵌入。
 *
 * 与插件 Wnd_Reset_Password_Form / Wnd_User_Center 对齐：邮箱通道始终可用，
 * 开启短信时增加手机通道并允许类型切换；登录用户预填其已绑定设备（只读）。
 */
final class ResetPasswordForm extends ModuleApiVue {
	/**
	 * 下发可用通道、默认通道、登录用户已绑定设备与文案。
	 * @return array<string, mixed> 前端初始化数据
	 */
	#[\Override]
	protected function buildModuleData(): array {
		$channels             = RegistrationPolicy::getResetPasswordChannels();
		$boundDevices         = array( 'email' => '', 'phone' => '' );
		if ( $this->currentUser !== null ) {
			$boundDevices['email'] = DeviceBinding::getBoundDevice( $this->currentUser->id, AuthCodePolicy::EMAIL );
			$boundDevices['phone'] = DeviceBinding::getBoundDevice( $this->currentUser->id, AuthCodePolicy::PHONE );

			// 登录用户只在已绑定设备的通道中切换，设备值由模板预填为只读。
			$boundChannels = array();
			foreach ( $channels as $item ) {
				if ( $boundDevices[ $item ] !== '' ) {
					$boundChannels[] = $item;
				}
			}
			if ( $boundChannels !== array() ) {
				$channels = $boundChannels;
			}
		}

		$channel   = $this->currentUser !== null ? AuthCodePolicy::EMAIL : RegistrationPolicy::getDefaultChannel();
		if ( ! in_array( $channel, $channels, true ) ) {
			$channel = $channels[0];
		}
		$requested = (string) ( $this->args['type'] ?? '' );
		if ( in_array( $requested, $channels, true ) ) {
			$channel = $requested;
		}

		return array(
			'channels'       => $channels,
			'defaultChannel' => $channel,
			'boundDevices'   => $boundDevices,
			'interval'       => AuthCodePolicy::getVerificationInterval(),
			'i18n'           => array(
				'title'           => __( 'Reset password', 'wkr' ),
				'email'           => __( 'Email', 'wkr' ),
				'phone'           => __( 'Phone', 'wkr' ),
				'code'            => __( 'Verification code', 'wkr' ),
				'sendCode'        => __( 'Send code', 'wkr' ),
				'newPassword'     => __( 'New password', 'wkr' ),
				'confirmPassword' => __( 'Confirm new password', 'wkr' ),
				'submit'          => __( 'Reset password', 'wkr' ),
				'submitting'      => __( 'Resetting…', 'wkr' ),
				'success'         => __( 'Password updated', 'wkr' ),
				'logIn'           => __( 'Log in', 'wkr' ),
				'show'            => __( 'Show password', 'wkr' ),
				'hide'            => __( 'Hide password', 'wkr' ),
				'close'           => __( 'Close', 'wkr' ),
			),
		);
	}
}
