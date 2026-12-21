<?php
declare( strict_types=1 );

namespace App\Api\Module\User;

use App\Api\ModuleApiVue;
use App\Http\HttpException;
use App\Http\Request;

/**
 * 账户密码修改模块：GET /api/module/user/account-form。
 *
 * 参考插件 Wnd_Account_Form 的密码修改部分，登录用户只能改自己的密码。
 * 提交走 action/user/update-password，需校验原密码与新密码二次确认。
 */
final class AccountForm extends ModuleApiVue {
	/**
	 * 菜单声明：归到账号分组，登录用户可见。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'Account',
			'group' => 'Account',
			'icon'  => 'key',
			'role'  => 'user',
			'order' => 70,
		);
	}

	/**
	 * 鉴权：要求登录。
	 * @param Request $request 当前请求
	 * @return void 未登录抛 401
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( $this->currentUser === null ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
	}

	/**
	 * 下发文案；模板不跑 PHP。
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildModuleData(): array {
		return array(
			'i18n' => array(
				'currentPassword' => __( 'Current password', 'wkr' ),
				'newPassword'     => __( 'New password', 'wkr' ),
				'confirmPassword' => __( 'Confirm new password', 'wkr' ),
				'save'            => __( 'Save', 'wkr' ),
				'saved'           => __( 'Saved', 'wkr' ),
				'showPassword'    => __( 'Show password', 'wkr' ),
				'hidePassword'    => __( 'Hide password', 'wkr' ),
			),
		);
	}
}
