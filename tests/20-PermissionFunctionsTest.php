<?php
declare( strict_types=1 );

use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\Http\Request;
use App\Auth\Auth;
use App\DB\Table\Wpdb;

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
	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY, user_status INTEGER DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT, option_value TEXT, autoload TEXT )' );
	$GLOBALS['wpdb'] = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	$medoo->insert( 'users', array( 'ID' => 7 ) );
	resetCacheState();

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
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Token::signToken( 7 );
	$_SERVER['REQUEST_METHOD']     = 'GET';
	$_SERVER['REQUEST_URI']        = '/';
	unset( $_COOKIE[ \App\Http\Cookie::TOKEN_NAME ] );

	try {
		Auth::resolveUser( Request::fromGlobals(), $database );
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
	assertFalse( is_manager() );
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
	assertFalse( is_manager() );
	assertTrue( current_user_can( 'edit_posts' ) );
	assertFalse( current_user_can( 'manage_options' ) );
} );

test( '全局能力函数按对象作者归属判断', function (): void {
	$fixture  = permissionFunctionFixture( array( 'author' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( current_user_can( 'edit_post', 7 ) );
	assertFalse( current_user_can( 'edit_post', 8 ) );
	assertTrue( current_user_can( 'delete_post', 7 ) );
	assertFalse( current_user_can( 'delete_post', 8 ) );
} );

test( '多角色下各角色便捷函数同时成立', function (): void {
	$fixture  = permissionFunctionFixture( array( 'author', 'editor' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( is_author() );
	assertTrue( is_editor() );
	assertFalse( is_administrator() );
	assertTrue( current_user_can( 'edit_post', 8 ) );
} );

test( '管理员身份下 is_administrator 成立', function (): void {
	$fixture  = permissionFunctionFixture( array( 'administrator' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( is_administrator() );
	assertFalse( is_author() );
	assertTrue( is_manager() );
	assertTrue( current_user_can( 'manage_options' ) );
} );

test( 'is_manager 对编辑与超级管理员成立，对作者不成立，并支持指定用户 ID', function (): void {
	$fixture  = permissionFunctionFixture( array( 'editor' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( is_manager() );
	assertTrue( is_manager( 7 ) );
	assertFalse( is_manager( 999 ) );
} );

test( '角色门槛按 user / editor / admin 层级判断', function (): void {
	$fixture  = permissionFunctionFixture( array( 'author' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( has_role_or_higher( 'user' ) );
	assertFalse( has_role_or_higher( 'editor' ) );
	assertFalse( has_role_or_higher( 'admin' ) );
	assertFalse( has_role_or_higher( 'unknown_role' ) );
} );

test( '编辑达到 editor 门槛但未达到 admin 门槛', function (): void {
	$fixture  = permissionFunctionFixture( array( 'editor' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( has_role_or_higher( 'user' ) );
	assertTrue( has_role_or_higher( 'editor' ) );
	assertFalse( has_role_or_higher( 'admin' ) );
} );

test( '管理员达到全部角色门槛', function (): void {
	$fixture  = permissionFunctionFixture( array( 'administrator' ) );
	$database = $fixture[1];
	resolvePermissionIdentity( $database );

	assertTrue( has_role_or_higher( 'user' ) );
	assertTrue( has_role_or_higher( 'editor' ) );
	assertTrue( has_role_or_higher( 'admin' ) );
} );

/**
 * 写入多名用户的角色，并把 $GLOBALS['wpdb'] 指向同一条内存连接。
 *
 * @param array<int, array<int, string>> $rolesByUser 用户 ID 到角色列表的映射
 * @return Database 已写好 usermeta 的数据库连接
 */
function permissionUsersFixture( array $rolesByUser ): Database {
	$values = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );

	$database = new Database( $config );
	$medoo    = $database->connection();
	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY, user_status INTEGER DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );

	foreach ( $rolesByUser as $userId => $roles ) {
		$medoo->insert( 'users', array( 'ID' => $userId ) );
		$caps = array();
		foreach ( $roles as $role ) {
			$caps[ $role ] = true;
		}
		$medoo->insert(
			'usermeta',
			array(
				'user_id'    => $userId,
				'meta_key'   => 'wp_capabilities',
				'meta_value' => serialize( $caps ),
			)
		);
	}

	$GLOBALS['wpdb'] = new Wpdb( $medoo, 'wp_', 'utf8mb4' );

	return $database;
}

test( '传入用户 ID 时按指定用户判断角色，不传仍按当前用户', function (): void {
	$database = permissionUsersFixture(
		array(
			7 => array( 'author' ),
			8 => array( 'administrator' ),
			9 => array( 'editor' ),
		)
	);
	resolvePermissionIdentity( $database );

	// 不传参判断当前用户（7，作者）
	assertTrue( is_author() );
	assertFalse( is_administrator() );

	// 传参判断指定用户
	assertTrue( is_administrator( 8 ) );
	assertFalse( is_author( 8 ) );
	assertTrue( is_editor( 9 ) );
	assertFalse( is_administrator( 9 ) );
	assertTrue( has_role( 'administrator', 8 ) );
	assertFalse( has_role( 'administrator', 7 ) );

	// 能力判断同样支持指定用户
	assertTrue( current_user_can( 'manage_options', null, 8 ) );
	assertFalse( current_user_can( 'manage_options', null, 7 ) );
	assertTrue( current_user_can( 'edit_post', 7, 7 ) );

	// 角色门槛支持指定用户
	assertTrue( has_role_or_higher( 'admin', 8 ) );
	assertFalse( has_role_or_higher( 'admin', 7 ) );

	// 不存在的用户按未登录处理
	assertFalse( is_administrator( 999 ) );
	assertFalse( has_role( 'author', 999 ) );
	assertFalse( has_role_or_higher( 'user', 999 ) );
	assertFalse( is_user_logged_in( 999 ) );
} );

test( '传入当前用户 ID 时复用请求级身份，不重复读取', function (): void {
	$database = permissionUsersFixture( array( 7 => array( 'author' ) ) );
	resolvePermissionIdentity( $database );

	$queriesBefore = $database->queryCount();
	assertTrue( is_author( 7 ) );
	assertSame( $queriesBefore, $database->queryCount() );
} );

test( 'admin-only 判断统一收口到 is_administrator，动态门槛与 post 能力判断保留', function (): void {
	$root = dirname( __DIR__ );

	$adminOnly = array(
		'src/Api/Module/Admin/Posts.php',
		'src/Api/Module/Admin/Attachments.php',
		'src/Api/Query/Admin/Option.php',
		'src/Frontend/PageRouter.php',
		'dashboard/index.php',
	);
	foreach ( $adminOnly as $rel ) {
		$source = file_get_contents( $root . '/' . $rel );
		assertNotSame( false, $source );
		assertTrue( str_contains( $source, 'is_administrator()' ) );
		assertTrue( ! str_contains( $source, "has_role_or_higher( 'admin' )" ) );
		assertTrue( ! str_contains( $source, "current_user_can( 'manage_options' )" ) );
	}

	// 菜单按各项声明的 role 动态过滤，不是固定 admin 判断，保留 has_role_or_higher。
	$menu = file_get_contents( $root . '/src/Frontend/DashboardMenu.php' );
	assertNotSame( false, $menu );
	assertTrue( str_contains( $menu, 'has_role_or_higher( $row[\'item\'][\'role\'] ?? \'user\' )' ) );

	// post 权限链保留能力判断。
	$postPermission = file_get_contents( $root . '/src/Permission/PostQueryPermission.php' );
	assertNotSame( false, $postPermission );
	assertTrue( str_contains( $postPermission, "current_user_can( 'manage_others' )" ) );
} );
