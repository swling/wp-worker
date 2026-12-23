<?php
declare( strict_types=1 );

namespace App\Api\Module\User;

use App\Api\ModuleApiVue;
use App\Auth\DeviceBinding;
use App\Http\HttpException;
use App\Http\Request;
use App\Verification\AuthCodePolicy;
use function __;

/**
 * 绑定 / 更换绑定邮箱或手机模块：GET /api/module/user/bind-account-form。
 *
 * 与插件 Wnd_Bind_Email_Form / Wnd_Bind_Phone_Form 对齐：
 * 已登录用户可见；下发当前通道绑定设备，换绑时要求当前密码、首次绑定免密码。
 */
final class BindAccountForm extends ModuleApiVue {
	/**
	 * 鉴权：要求登录。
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
	 * 下发可用通道、当前绑定设备、是否换绑与发码间隔。
	 * @return array<string, mixed> 前端初始化数据
	 */
	#[\Override]
	protected function buildModuleData(): array {
		$channels = array( AuthCodePolicy::EMAIL );
		if ( AuthCodePolicy::isPhoneEnabled() ) {
			$channels[] = AuthCodePolicy::PHONE;
		}

		$channel = (string) ( $this->args['type'] ?? AuthCodePolicy::EMAIL );
		if ( ! in_array( $channel, $channels, true ) ) {
			$channel = AuthCodePolicy::EMAIL;
		}

		$emailDevice = DeviceBinding::getBoundDevice( $this->currentUser->id, AuthCodePolicy::EMAIL );
		$phoneDevice = DeviceBinding::getBoundDevice( $this->currentUser->id, AuthCodePolicy::PHONE );
		$boundDevice = $channel === AuthCodePolicy::EMAIL ? $emailDevice : $phoneDevice;

		return array(
			'channels'       => $channels,
			'defaultChannel' => $channel,
			'boundDevices'   => array(
				'email' => $emailDevice,
				'phone' => $phoneDevice,
			),
			'boundDevice'    => $boundDevice,
			'needPassword'   => $boundDevice !== '',
			'interval'       => AuthCodePolicy::getVerificationInterval(),
			'i18n'           => array(
				'title'           => __( 'Bind account', 'wkr' ),
				'email'           => __( 'Email', 'wkr' ),
				'phone'           => __( 'Phone', 'wkr' ),
				'current'         => __( 'Current bound device', 'wkr' ),
				'none'            => __( 'Not bound', 'wkr' ),
				'newDevice'       => __( 'New device', 'wkr' ),
				'currentPassword' => __( 'Current password', 'wkr' ),
				'code'            => __( 'Verification code', 'wkr' ),
				'sendCode'        => __( 'Send code', 'wkr' ),
				'submit'          => __( 'Save', 'wkr' ),
				'submitting'      => __( 'Saving…', 'wkr' ),
				'success'         => __( 'Device bound', 'wkr' ),
				'show'            => __( 'Show password', 'wkr' ),
				'hide'            => __( 'Hide password', 'wkr' ),
				'close'           => __( 'Close', 'wkr' ),
			),
		);
	}
}
