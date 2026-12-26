<?php
declare( strict_types=1 );

namespace App\Api\Module\Admin;

use App\Api\Module\Overview as PersonalOverview;
use App\Http\HttpException;
use App\Http\Request;

use function is_administrator;

/**
 * 管理员概览模块：GET /api/module/admin/overview。
 *
 * 在普通用户概览（站点信息 + 健康探测）之上展示最近注册用户，列表数据走
 * wkr_query('users', ...)（该查询接口仅管理员可读）。模板由模块路径推导为
 * src/Api/ModuleVue/admin/overview.vue，继承普通概览的 module_data 与 i18n 构造。
 */
final class Overview extends PersonalOverview {
	/**
	 * 菜单声明：id 由类名约定为 admin/overview，role=admin 让菜单仅管理员可见；与 checkAccess 同门槛。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'Site Overview',
			'group' => 'Manage',
			'icon'  => 'gauge-high',
			'role'  => 'admin',
			'order' => 10,
		);
	}

	/**
	 * 鉴权：先复用父类拦匿名，再按管理员门槛返 403。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		parent::checkAccess( $request );

		if ( ! is_administrator() ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}
	}

	/**
	 * 文案在普通概览基础上追加最近注册用户区块所需词条。
	 * @return array<string, string>
	 */
	#[\Override]
	protected static function buildI18n(): array {
		return parent::buildI18n() + array(
			'recentUsers' => __( 'Recent users', 'wkr' ),
			'user'        => __( 'User', 'wkr' ),
			'email'       => __( 'Email', 'wkr' ),
			'registered'  => __( 'Registered', 'wkr' ),
			'noUsers'     => __( 'No users yet', 'wkr' ),
		);
	}
}
