<?php
declare( strict_types=1 );

use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\Http\Request;
use App\Auth\Auth;

/**
 * 全局权限函数：读请求级身份，覆盖未登录默认值、角色与能力、对象级能力。
 */

/**
 * 构造已配置的测试依赖，并把指定角色写入内存库的 usermeta。
 *
 * @param array<int, string> $roles 写入 wp_capabilities 的角色
 * @return array{0: Config, 1: Database} 配置与数据库连接
 */
function permissionFunctionFixture( array $roles ): array {
	$values = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );

	$database = new Database( $config );
	$medoo    = $database->connection();
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );

	$caps = array();
	foreach ( $roles as $role ) {
		$caps[ $role ] = true;
	}
	$medoo->insert(
		'usermeta',
		array(
			'user_id'    => 7,
			'meta_key'   => 'wp_capabilities',
			'meta_value' => serialize( $caps ),
		)
	);

	return array( $config, $database );
}

/**
 * 用 Bearer 令牌解析指定数据库连接上的身份。
 *
 * @param Database $database 已写入 usermeta 的数据库连接
 * @return void 无返回值，解析结果留在 Auth 的请求级缓存
 */
function resolvePermissionIdentity( Database $database ): void {
	$backup = $_SERVER;
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Token::sign( 7 );
	$_SERVER['REQUEST_METHOD']     = 'GET';
	$_SERVER['REQUEST_URI']        = '/';
	unset( $_COOKIE[ \App\Http\Cookie::TOKEN_NAME ] );

	try {
		Auth::user( Request::fromGlobals(), $database );
	} finally {
		$_SERVER = $backup;
	}
}

test( '未登录时全局权限函数返回安全默认值', function (): void {
	$values = fixtureConfig();
	$config = Config::fromArray( $values );
	Auth::configure( $config );

	assertFalse( is_user_logged_in() );
	assertSame( 0, get_current_user_id() );
	assertFalse( current_user_can( 'read' ) );
	assertFalse( current_user_can( 'edit_post', 7 ) );
	assertFalse( has_role( 'author' ) );
	assertFalse( is_author() );
	assertFalse( is_editor() );
	assertFalse( is_administrator() );
} );

test( '解析作者身份后全局函数返回登录态、角色与能力', function (): void {
	$fixture  = permissionFunctionFixture( array( 'author' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( is_user_logged_in() );
	assertSame( 7, get_current_user_id() );
	assertTrue( has_role( 'author' ) );
	assertTrue( is_author() );
	assertFalse( is_editor() );
	assertFalse( is_administrator() );
	assertTrue( current_user_can( 'edit_posts' ) );
	assertFalse( current_user_can( 'manage_options' ) );
} );

test( '全局能力函数按对象作者归属判断', function (): void {
	$fixture  = permissionFunctionFixture( array( 'author' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( current_user_can( 'edit_post', 7 ) );
	assertFalse( current_user_can( 'edit_post', 8 ) );
	assertTrue( current_user_can( 'publish_post', 7 ) );
	assertFalse( current_user_can( 'publish_post', 8 ) );
} );

test( '多角色下各角色便捷函数同时成立', function (): void {
	$fixture  = permissionFunctionFixture( array( 'author', 'editor' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( is_author() );
	assertTrue( is_editor() );
	assertFalse( is_administrator() );
	assertTrue( current_user_can( 'edit_others_posts' ) );
} );

test( '管理员身份下 is_administrator 成立', function (): void {
	$fixture  = permissionFunctionFixture( array( 'administrator' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( is_administrator() );
	assertFalse( is_author() );
	assertTrue( current_user_can( 'manage_options' ) );
} );
