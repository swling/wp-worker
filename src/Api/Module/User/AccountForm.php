<?php
declare( strict_types=1 );

namespace App\Api\Module\User;

use App\Api\ModuleApiForm;
use App\Form\FormBuilder;
use App\Http\HttpException;
use App\Http\Request;

/**
 * 账户密码修改模块：GET /api/module/user/account-form。
 *
 * 参考插件 Wnd_Account_Form 的密码修改部分，登录用户只能改自己的密码。
 * 提交走 action/user/update-password，需校验原密码与新密码二次确认。
 */
final class AccountForm extends ModuleApiForm {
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
	 * 用 FormBuilder 声明密码表单结构，直接作为 type=form 的 structure 输出。
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildFormStructure(): array {
		$builder = new FormBuilder();
		$builder->setAction( 'user/update-password' );
		$builder->setPayloadRoot( 'user' );
		$builder->setSubmit( __( 'Save', 'wkr' ) );
		$builder->setSavedMessage( __( 'Saved', 'wkr' ) );
		$builder->setRequiredMessage( __( 'Please fill in all required fields', 'wkr' ) );

		$builder->addPassword( array(
			'name'      => 'current_password',
			'label'     => __( 'Current password', 'wkr' ),
			'required'  => true,
			'icon_left' => 'fa-solid fa-lock',
		) );
		$builder->addPassword( array(
			'name'      => 'password',
			'label'     => __( 'New password', 'wkr' ),
			'required'  => true,
			'icon_left' => 'fa-solid fa-lock',
		) );
		$builder->addPassword( array(
			'name'      => 'password_confirmation',
			'label'     => __( 'Confirm new password', 'wkr' ),
			'required'  => true,
			'icon_left' => 'fa-solid fa-lock',
		) );

		// 提交按钮之后以低调的文字链接水平提供绑定设备与验证码重置密码入口，不抢主提交按钮焦点。
		$builder->setFooterHtml(
			'<a href="#" class="is-size-7 has-text-grey" onclick="wkr_ajax_modal(\'user/bind-account-form\'); return false;">' .
			esc_html__( 'Bind account', 'wkr' ) .
			'</a>' .
			'<span class="mx-2 is-size-7 has-text-grey-light">·</span>' .
			'<a href="#" class="is-size-7 has-text-grey" onclick="wkr_ajax_modal(\'user/reset-password-form\'); return false;">' .
			esc_html__( 'Reset password', 'wkr' ) .
			'</a>'
		);

		return $builder->getStructure();
	}
}
