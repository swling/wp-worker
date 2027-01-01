<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\Frontend\PageRouter;
use App\Http\Cookie;
use App\Http\Request;
use App\Http\Response;

/**
 * 面板权限：身份从 usermeta 读取；
 * 未登录 → dashboard_data.loggedIn=false，外壳（含 moduleHost）仍渲染，登录作为模块挂进内容区；
 * 已登录 → dashboard_data.menus 按 role 字段过滤（wkr_admin_menu filter 之后经 has_role_or_higher）。
 */

/**
 * 构造一次面板请求并解析身份，返回路由响应。
 *
 * @param ?string $role 写入 wp_capabilities 的角色；null 表示库中没有该用户
 * @param bool $withToken 是否带 cookie 令牌
 * @return Response 面板响应
 */
function dashboardPermissionResponse( ?string $role, bool $withToken ): Response {
	$values = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );

	$database = new Database( $config );
	$medoo    = $database->connection();
	$GLOBALS['wpdb'] = $database->wpdb();
	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY, user_status INTEGER DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );

	if ( $role !== null ) {
		$medoo->insert( 'users', array( 'ID' => 7 ) );
		$medoo->insert(
			'usermeta',
			array(
				'user_id'    => 7,
				'meta_key'   => 'wp_capabilities',
				'meta_value' => serialize( array( $role => true ) ),
			)
		);
	}

	$cookieBackup              = $_COOKIE;
	$_SERVER['REQUEST_URI']    = PageRouter::ADMIN_PATH;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['WKR_THEME']      = 'default';
	unset( $_SERVER['HTTP_AUTHORIZATION'], $_GET );
	$_GET = array();

	if ( $withToken ) {
		$_COOKIE[ Cookie::TOKEN_NAME ] = Token::signToken( 7 );
	} else {
		unset( $_COOKIE[ Cookie::TOKEN_NAME ] );
	}

	$request = Request::fromGlobals();
	Auth::resolveUser( $request, $database );
	$_COOKIE = $cookieBackup;

	return ( new PageRouter() )->dispatch( $request );
}

/**
 * 追加一个 role=admin 的菜单项，用于验证按角色过滤。
 *
 * @return Closure 过滤器回调，调用方负责在用例结束后移除
 */
function dashboardSettingsMenuFilter(): Closure {
	return static function ( array $menu ): array {
		$menu[] = array(
			'id'    => 'settings-test',
			'label' => 'Settings Test',
			'group' => 'Test',
			'icon'  => 'gear',
			'role'  => 'admin',
		);

		return $menu;
	};
}

test( '面板未登录：loggedIn=false，外壳仍渲染 moduleHost（登录作为模块挂载，不再整屏接管）', function (): void {
	$response = dashboardPermissionResponse( null, false );
	$body     = responseBody( $response );

	assertSame( 200, $response->getStatus() );
	assertTrue( str_contains( $body, '"loggedIn":false' ) );
	assertTrue( str_contains( $body, 'ref="moduleHost"' ) );
} );

test( '令牌对应用户不存在时按未登录处理', function (): void {
	$response = dashboardPermissionResponse( null, true );
	$body     = responseBody( $response );

	assertSame( 200, $response->getStatus() );
	assertTrue( str_contains( $body, '"loggedIn":false' ) );
} );

test( 'author 登录：overview 可见，role=admin 的追加项被过滤掉', function (): void {
	$addSettings = dashboardSettingsMenuFilter();
	add_filter( 'wkr_admin_menu', $addSettings );

	try {
		$body = responseBody( dashboardPermissionResponse( 'author', true ) );

		assertTrue( str_contains( $body, '"loggedIn":true' ) );
		assertTrue( str_contains( $body, '"id":"overview"' ) );
		assertFalse( str_contains( $body, '"id":"admin/overview"' ) );
		assertFalse( str_contains( $body, '"id":"settings-test"' ) );
	} finally {
		remove_filter( 'wkr_admin_menu', $addSettings );
	}
} );

test( 'administrator 登录：role=admin 的追加项出现在 dashboard_data.menus', function (): void {
	$addSettings = dashboardSettingsMenuFilter();
	add_filter( 'wkr_admin_menu', $addSettings );

	try {
		$body = responseBody( dashboardPermissionResponse( 'administrator', true ) );

		assertTrue( str_contains( $body, '"id":"admin/overview"' ) );
		assertTrue( str_contains( $body, '"id":"settings-test"' ) );
		assertTrue( str_contains( $body, '"role":"admin"' ) );
	} finally {
		remove_filter( 'wkr_admin_menu', $addSettings );
	}
} );
