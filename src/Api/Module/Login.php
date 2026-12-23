<?php
declare( strict_types=1 );

namespace App\Api\Module;

use App\Api\ModuleApiVue;
use App\Auth\RegistrationPolicy;

/**
 * 登录模块：GET /api/module/login。
 *
 * 独立成模块、而非内嵌进 dashboard 外壳，是为了「在任意容器复用」——它就是一段自带
 * <script> 的 HTML，前端 wkr_ajax_embed 塞进任何容器（面板整页、或弹窗）都能挂载并提交。
 *
 * 游客可访问：本类不覆盖 checkAccess（BaseApi 默认放行），故未登录也能取到登录框；
 * 这与其他模块默认要求登录正好相反，是登录入口的必要例外。
 *
 * 不进面板菜单：未列入 App\Frontend\DashboardMenu::coreClasses()，所以 dashboard 菜单里没有它，
 * 但 Router 仍按类名解析 /api/module/login，供外壳与弹窗主动 embed。
 *
 * 模板见平行的 src/Api/ModuleVue/login.vue（自挂载，收尾走 wkr_mount_vue）；
 * 可见文案经 module_data.i18n 服务端翻译后下发（模板被 file_get_contents 原样读取、不跑 PHP）。
 */
final class Login extends ModuleApiVue {
	/**
	 * 下发给 login.vue 的文案；模板不执行 PHP，故表单标签在此翻译后随 module_data 给出。
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildModuleData(): array {
		return array(
			'registrationEnabled' => RegistrationPolicy::isRegistrationOpen(),
			'i18n'                => array(
				'account'     => __( 'Account', 'wkr' ),
				// 本项目后端最终按 用户名 / 邮箱 / 手机 三种标识登录，placeholder 如实列出。
				'accountHint' => __( 'Username, email or phone', 'wkr' ),
				'password'    => __( 'Password', 'wkr' ),
				'submit'      => __( 'Log in', 'wkr' ),
				'submitting'  => __( 'Logging in…', 'wkr' ),
				'show'        => __( 'Show password', 'wkr' ),
				'hide'        => __( 'Hide password', 'wkr' ),
				'noAccount'   => __( 'No account yet?', 'wkr' ),
				'register'    => __( 'Register', 'wkr' ),
				'close'       => __( 'Close', 'wkr' ),
			),
		);
	}
}
