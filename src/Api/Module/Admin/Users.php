<?php
declare( strict_types=1 );

namespace App\Api\Module\Admin;

use App\Api\ModuleApiVue;
use App\Http\HttpException;
use App\Http\Request;

/**
 * 管理员用户列表模块：GET /api/module/admin/users。
 *
 * 照搬插件 Wnd_Users：本类只备好 module_data（param + tabs），模板放平行的
 * src/Api/ModuleVue/admin/users.vue，筛选环由插件同款 Filter 基类驱动，
 * 列表数据走 wkr_query('admin/users', param)（详情见模板）。
 *
 * 与插件的差异仅在数据源与角色集合：筛选选项来自本项目 CapabilityMap 声明的三角色，
 * 列表查询走本项目的 query/admin/users（含 wnd_users 统计）。
 */
final class Users extends ModuleApiVue {
	/**
	 * 菜单声明：id 由类名约定为 admin/users（Router 拼 /api/module/admin/users）。
	 * role=admin 让菜单仅管理员可见；与 checkAccess 同门槛。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'Users',
			'group' => 'Manage',
			'icon'  => 'users',
			'role'  => 'admin',
			'order' => 30,
		);
	}

	/**
	 * 模板路径：模块 id 为 admin/users，模板按插件约定命名 admin/users.vue。
	 * @return string 模板相对路径
	 */
	#[\Override]
	protected function getTemplateRelPath(): string {
		return 'admin/users.vue';
	}

	/**
	 * 鉴权：先拦匿名返 401，再按 admin 角色门槛返 403。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		unset( $request );
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
		if ( ! is_administrator() ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}
	}

	/**
	 * 下发给 users.vue 的 module_data：param 是筛选初值，tabs 是三组筛选按钮，
	 * i18n 是模板可见文案（模板不跑 PHP）。
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildModuleData(): array {
		return array(
			'param' => $this->buildParam(),
			'tabs'  => array( static::buildOrderbyTab(), static::buildStatusTab(), static::buildRoleTab() ),
			'i18n'  => static::buildI18n(),
		);
	}

	/**
	 * 排序筛选组：注册时间走 users 列，其余三个走 query/admin/users 的统计 JOIN。
	 * @return array<string, mixed>
	 */
	private static function buildOrderbyTab(): array {
		return array(
			'label'   => __( 'Order by', 'wkr' ),
			'key'     => 'orderby',
			'options' => array(
				__( 'Registered', 'wkr' )  => 'user_registered',
				__( 'Post count', 'wkr' )  => 'post_count',
				__( 'Login count', 'wkr' ) => 'login_count',
				__( 'Last login', 'wkr' )  => 'last_login',
			),
		);
	}

	/**
	 * 状态筛选组：全部不传参，已封禁传 _meta_status=banned。
	 * @return array<string, mixed>
	 */
	private static function buildStatusTab(): array {
		return array(
			'label'   => __( 'Status', 'wkr' ),
			'key'     => '_meta_status',
			'options' => array(
				__( 'All', 'wkr' )     => '',
				__( 'Banned', 'wkr' )  => 'banned',
				__( 'Active', 'wkr' )  => 'ok',
			),
		);
	}

	/**
	 * 角色筛选组：选项与 CapabilityMap 声明的三角色一致，键名即角色名。
	 * @return array<string, mixed>
	 */
	private static function buildRoleTab(): array {
		$options = array( __( 'All', 'wkr' ) => '' );
		foreach ( array( 'administrator', 'editor', 'author' ) as $role ) {
			$options[ $role ] = $role;
		}

		return array(
			'label'   => __( 'Role', 'wkr' ),
			'key'     => 'role',
			'options' => $options,
		);
	}

	/**
	 * 照搬插件 'param' => $args：外壳把 hash 参数随 embed 请求传来，缓存到 $this->args，
	 * 原样下发后 Filter 的 init_param 即带上刷新前的筛选。
	 * @return array<string, mixed>
	 */
	private function buildParam(): array {
		$param            = $this->args;
		$param['orderby'] = $param['orderby'] ?? 'user_registered';

		return $param;
	}

	/**
	 * 模板界面文案。
	 * @return array<string, string>
	 */
	private static function buildI18n(): array {
		return array(
			'search'      => __( 'Search', 'wkr' ),
			'info'        => __( 'Info', 'wkr' ),
			'status'      => __( 'Status', 'wkr' ),
			'delete'      => __( 'Delete', 'wkr' ),
			'noUsers'     => __( 'No users found', 'wkr' ),
			'never'       => __( 'Never', 'wkr' ),
			'logins'      => __( 'logins', 'wkr' ),
			'notAvailable'=> __( 'N/A', 'wkr' ),
			'banned'      => __( 'Banned', 'wkr' ),
			'active'      => __( 'Active', 'wkr' ),
		);
	}
}
