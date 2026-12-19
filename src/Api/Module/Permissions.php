<?php
declare( strict_types=1 );

namespace App\Api\Module;

use App\Api\ModuleApiVue;
use App\Http\HttpException;
use App\Http\Request;

/**
 * 权限查看模块：GET /api/module/permissions。
 *
 * 按新机制移植历史版：本类是 Vue 模块（继承 ModuleApiVue），不在 PHP 里拼 HTML，
 * 只声明权限门槛与 module_data；模板在平行的 src/Api/ModuleVue/permissions.vue。
 * 登录用户、角色与能力由前端复用现有接口 GET /api/query/auth/session，
 * 不新增后端接口、不重复实现权限判断，便于对照测试 CapabilityMap 与令牌解析结果。
 * 可见文案经 module_data.i18n 服务端翻译后下发（.vue 由 file_get_contents 原样读取，不跑 PHP）。
 */
final class Permissions extends ModuleApiVue {
	/**
	 * 菜单声明：id 约定为 permissions，显示属性在此声明。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'Permissions',
			'group' => 'Manage',
			'icon'  => 'key',
			'order' => 20,
		);
	}

	/**
	 * 鉴权：复用框架钩子 checkAccess，要求已登录；未登录抛 401。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
	}

	/**
	 * module_data：本模块不自带业务数据（全部由前端读 session），只下发已翻译文案。
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildModuleData(): array {
		return array(
			'i18n' => array(
				'currentUser'    => __( 'Current user', 'wkr' ),
				'loggedIn'       => __( 'Logged in', 'wkr' ),
				'userId'         => __( 'User ID', 'wkr' ),
				'roles'          => __( 'Roles', 'wkr' ),
				'capabilities'   => __( 'Capabilities', 'wkr' ),
				'noCapabilities' => __( 'No capabilities', 'wkr' ),
				'refresh'        => __( 'Refresh', 'wkr' ),
				'loading'        => __( 'Loading…', 'wkr' ),
			),
		);
	}
}
