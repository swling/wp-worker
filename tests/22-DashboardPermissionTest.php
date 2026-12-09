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
 * 面板权限：身份从 usermeta 读取，登录态与菜单按角色过滤。
 * 只覆盖面板外壳，不覆盖模块接口与动作接口的权限。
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
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );

	if ( $role !== null ) {
		$medoo->insert(
			'usermeta',
			array(
				'user_id'    => 7,
				'meta_key'   => 'wp_capabilities',
				'meta_value' => serialize( array( $role => true ) ),
			)
		);
	}

	$cookieBackup                  = $_COOKIE;
	$_SERVER['REQUEST_URI']        = PageRouter::ADMIN_PATH;
	$_SERVER['REQUEST_METHOD']     = 'GET';
	$_SERVER['WKR_THEME']          = 'default';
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
 * 追加一个仅管理员可见的测试菜单项，用于验证按角色过滤。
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

test( '面板未登录时只输出登录壳，不下发菜单', function (): void {
	$response = dashboardPermissionResponse( null, false );
	$body     = responseBody( $response );

	assertSame( 200, $response->status() );
	assertTrue( str_contains( $body, 'window.WKR_ADMIN_LOGGED_IN = false;' ) );
	assertTrue( str_contains( $body, 'login-screen' ) );
	assertFalse( str_contains( $body, '"id":"overview"' ) );
	assertFalse( str_contains( $body, '"id":"permissions"' ) );
} );

test( '令牌对应用户不存在时按未登录处理', function (): void {
	$response = dashboardPermissionResponse( null, true );
	$body     = responseBody( $response );

	assertSame( 200, $response->status() );
	assertTrue( str_contains( $body, 'window.WKR_ADMIN_LOGGED_IN = false;' ) );
	assertFalse( str_contains( $body, '"id":"overview"' ) );
} );

test( '面板身份来自 usermeta，author 看不到管理员菜单项', function (): void {
	$addSettings = dashboardSettingsMenuFilter();
	add_filter( 'wkr_admin_menu', $addSettings );

	try {
		$response = dashboardPermissionResponse( 'author', true );
		$body     = responseBody( $response );

		assertSame( 200, $response->status() );
		assertTrue( str_contains( $body, 'window.WKR_ADMIN_LOGGED_IN = true;' ) );
		assertTrue( str_contains( $body, '"id":"overview"' ) );
		assertTrue( str_contains( $body, '"id":"posts"' ) );
		assertTrue( str_contains( $body, '"id":"permissions"' ) );
		assertFalse( str_contains( $body, '"id":"settings-test"' ) );
	} finally {
		remove_filter( 'wkr_admin_menu', $addSettings );
	}
} );

test( '面板管理员看得到管理员菜单项', function (): void {
	$addSettings = dashboardSettingsMenuFilter();
	add_filter( 'wkr_admin_menu', $addSettings );

	try {
		$body = responseBody( dashboardPermissionResponse( 'administrator', true ) );

		assertTrue( str_contains( $body, '"id":"settings-test"' ) );
		assertTrue( str_contains( $body, '"role":"admin"' ) );
	} finally {
		remove_filter( 'wkr_admin_menu', $addSettings );
	}
} );
