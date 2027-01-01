<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Auth\PasswordHash;
use App\Auth\SessionVersion;
use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\DB\LoggedMedoo;
use App\DB\Table\Wpdb;
use App\Http\Request;
use App\Router;

/**
 * 用户资料编辑与账户密码修改模块回归：模块装载、资料写入、密码校验与修改。
 */

/**
 * 建内存库并插入一名作者用户，返回连接与 medoo。
 *
 * @return array{Database, LoggedMedoo}
 */
function userProfileFixture(): array {
	$values = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );

	$database = new Database( $config );
	$medoo    = $database->connection();

	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY AUTOINCREMENT, user_login TEXT, user_pass TEXT, user_nicename TEXT, user_email TEXT, user_url TEXT, user_registered TEXT, user_activation_key TEXT, user_status INTEGER DEFAULT 0, display_name TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_users ( ID INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, balance REAL DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT, option_value TEXT, autoload TEXT )' );

	$medoo->insert(
		'users',
		array(
			'ID'              => 7,
			'user_login'      => 'testuser',
			'user_pass'       => PasswordHash::hashPassword( 'oldpass123' ),
			'user_nicename'   => 'testuser',
			'user_email'      => 'test@example.com',
			'user_url'        => '',
			'user_registered' => '2024-01-01 00:00:00',
			'display_name'    => 'Test User',
		)
	);
	$medoo->insert(
		'usermeta',
		array(
			'user_id'    => 7,
			'meta_key'   => 'wp_capabilities',
			'meta_value' => serialize( array( 'author' => true ) ),
		)
	);
	$medoo->insert( 'wnd_users', array( 'user_id' => 7 ) );

	$GLOBALS['wpdb'] = new Wpdb( $medoo, 'wp_', 'utf8mb4' );

	return array( $database, $medoo );
}

/**
 * 以指定身份分发请求并返回 JSON 信封。
 *
 * @param Database $database 已建库的数据库
 * @param string $path 请求路径
 * @param string $method 请求方法
 * @param ?int $userId 登录用户 ID，null 为匿名
 * @param array<string, mixed> $params 查询串或表单参数
 * @return array<string, mixed>
 */
function userProfileDispatch( Database $database, string $path, string $method, ?int $userId, array $params = array() ): array {
	$backupServer = $_SERVER;
	$backupGet    = $_GET;
	$backupPost   = $_POST;
	$backupCookie = $_COOKIE;

	$_SERVER['REQUEST_METHOD'] = $method;
	$_SERVER['REQUEST_URI']    = $path;
	unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['CONTENT_TYPE'] );
	$_GET    = array();
	$_POST   = array();
	$_COOKIE = array();
	if ( $userId !== null ) {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Token::signToken( $userId );
	}
	if ( $method === 'POST' ) {
		$_POST = $params;
	} else {
		$_GET = $params;
	}

	try {
		$request = Request::fromGlobals();
		Auth::clearCurrentUser();
		Auth::resolveUser( $request, $database );
		$response = ( new Router( $database ) )->dispatch( $request );

		$level = error_reporting( 0 );
		ob_start();
		$response->send();
		$raw = (string) ob_get_clean();
		error_reporting( $level );

		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : array();
	} finally {
		$_SERVER = $backupServer;
		$_GET    = $backupGet;
		$_POST   = $backupPost;
		$_COOKIE = $backupCookie;
	}
}

test( '资料模块：登录用户拿到 type=form 的表单结构', function (): void {
	$database = userProfileFixture()[0];
	$body     = userProfileDispatch( $database, '/api/module/user/profile-form', 'GET', 7 );

	assertSame( 200, $body['status'] );
	assertSame( 'form', $body['data']['type'] );
	assertSame( '/api/module/user/profile-form', $body['data']['request_url'] );
	assertTrue( is_array( $body['data']['structure'] ) );

	$form = $body['data']['structure'];
	assertSame( 'user/update-profile', $form['action'] );
	assertSame( 'user', $form['payload_root'] );
	assertSame( 4, count( $form['fields'] ) );
	assertSame( 'image_upload', $form['fields'][0]['type'] );
	assertSame( 'avatar', $form['fields'][0]['props']['metaKey'] );
	assertSame( 0, $form['fields'][0]['props']['postParent'] );
	assertSame( 'display_name', $form['fields'][1]['name'] );
	assertSame( 'Test User', $form['fields'][1]['value'] );
	assertTrue( $form['fields'][1]['required'] );
	assertSame( 'user_url', $form['fields'][2]['name'] );
	assertSame( 'description', $form['fields'][3]['name'] );
	assertSame( 'richtext', $form['fields'][3]['type'] );
	assertSame( '', $form['fields'][3]['value'] );
	assertFalse( $form['fields'][3]['props']['allowImage'] );
} );

test( '资料模块：匿名返回 401', function (): void {
	$database = userProfileFixture()[0];
	$body     = userProfileDispatch( $database, '/api/module/user/profile-form', 'GET', null );

	assertSame( 401, $body['status'] );
	assertSame( 'unauthorized', $body['error']['code'] );
} );

test( '账户模块：登录用户拿到密码表单结构', function (): void {
	$database = userProfileFixture()[0];
	$body     = userProfileDispatch( $database, '/api/module/user/account-form', 'GET', 7 );

	assertSame( 200, $body['status'] );
	assertSame( 'form', $body['data']['type'] );
	assertTrue( is_array( $body['data']['structure'] ) );

	$form = $body['data']['structure'];
	assertSame( 'user/update-password', $form['action'] );
	assertSame( 'user', $form['payload_root'] );
	assertSame( 'current_password', $form['fields'][0]['name'] );
	assertSame( 'password', $form['fields'][1]['name'] );
	assertSame( 'password_confirmation', $form['fields'][2]['name'] );
	assertSame( 3, count( $form['fields'] ) );
	assertTrue( $form['fields'][0]['required'] );
	// 密码可见走每字段眼睛按钮，不再有全表单 toggle；三个密码框都带 lock 图标。
	assertSame( 'fa-solid fa-lock', $form['fields'][0]['icon_left'] );
	assertSame( 'fa-solid fa-lock', $form['fields'][1]['icon_left'] );
	assertSame( 'fa-solid fa-lock', $form['fields'][2]['icon_left'] );
	// 辅助入口在提交按钮之后的页脚区，以灰色文字链接水平并列，不用按钮抢焦点。
	assertSame( '', $form['header_html'] );
	$footer = $form['footer_html'];
	assertTrue( str_contains( $footer, "wkr_ajax_modal('user/bind-account-form')" ) );
	assertTrue( str_contains( $footer, "wkr_ajax_modal('user/reset-password-form')" ) );
	assertTrue( str_contains( $footer, 'is-size-7 has-text-grey' ) );
	assertFalse( str_contains( $footer, 'class="button' ) );
} );

test( '资料更新：写入核心列与 user meta，且只改自己', function (): void {
	$fixture  = userProfileFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];

	$body = userProfileDispatch(
		$database,
		'/api/action/user/update-profile',
		'POST',
		7,
		array(
			'user' => array(
				'ID'           => 999,
				'display_name' => 'Updated Name',
				'user_url'     => 'https://example.com',
				'description'  => 'My bio',
			),
		)
	);

	assertSame( 200, $body['status'] );
	assertSame( 7, $body['data']['ID'] );
	assertSame( 'Updated Name', $medoo->get( 'users', 'display_name', array( 'ID' => 7 ) ) );
	assertSame( 'https://example.com', $medoo->get( 'users', 'user_url', array( 'ID' => 7 ) ) );
	$wndMeta = unserialize( (string) $medoo->get( 'usermeta', 'meta_value', array( 'user_id' => 7, 'meta_key' => 'wnd_meta' ) ) );
	assertSame( 'My bio', $wndMeta['description'] );
} );

test( '资料更新：夹带特权字段与任意 meta 键一律忽略', function (): void {
	$fixture  = userProfileFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	$before   = $medoo->get( 'users', '*', array( 'ID' => 7 ) );

	$body = userProfileDispatch(
		$database,
		'/api/action/user/update-profile',
		'POST',
		7,
		array(
			'user' => array(
				'description'     => 'Safe bio',
				'role'            => 'administrator',
				'user_email'      => 'hijack@example.com',
				'user_pass'       => 'hacked',
				'wp_capabilities' => array( 'administrator' => true ),
				'status'          => 'active',
				'avatar'          => 999,
			),
		)
	);

	assertSame( 200, $body['status'] );
	assertSame( $before['user_email'], $medoo->get( 'users', 'user_email', array( 'ID' => 7 ) ) );
	assertSame( $before['user_pass'], $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) ) );
	assertSame( $before['display_name'], $medoo->get( 'users', 'display_name', array( 'ID' => 7 ) ) );
	assertSame( serialize( array( 'author' => true ) ), $medoo->get( 'usermeta', 'meta_value', array( 'user_id' => 7, 'meta_key' => 'wp_capabilities' ) ) );
	assertSame( null, $medoo->get( 'usermeta', 'umeta_id', array( 'user_id' => 7, 'meta_key' => 'status' ) ) );
	$wndMeta = unserialize( (string) $medoo->get( 'usermeta', 'meta_value', array( 'user_id' => 7, 'meta_key' => 'wnd_meta' ) ) );
	assertSame( array( 'description' => 'Safe bio' ), $wndMeta );
} );

test( '资料更新：匿名返回 401', function (): void {
	$database = userProfileFixture()[0];
	$body     = userProfileDispatch(
		$database,
		'/api/action/user/update-profile',
		'POST',
		null,
		array( 'user' => array( 'display_name' => 'Nope' ) )
	);

	assertSame( 401, $body['status'] );
} );

test( '密码修改：原密码正确时写入新哈希，旧密码失效', function (): void {
	$fixture  = userProfileFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	$oldToken = Token::signToken( 7 );

	$body = userProfileDispatch(
		$database,
		'/api/action/user/update-password',
		'POST',
		7,
		array(
			'user' => array(
				'current_password'      => 'oldpass123',
				'password'              => 'newpass456',
				'password_confirmation' => 'newpass456',
			),
		)
	);

	assertSame( 200, $body['status'] );
	assertSame( 7, $body['data']['ID'] );
	$hash = (string) $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) );
	assertTrue( Auth::verifyPassword( 'newpass456', $hash ) );
	assertFalse( Auth::verifyPassword( 'oldpass123', $hash ) );
	assertTrue( SessionVersion::getCurrentVersion( 7 ) !== SessionVersion::DEFAULT_VERSION );

	$backupServer = $_SERVER;
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $oldToken;
	try {
		Auth::clearCurrentUser();
		assertTrue( Auth::resolveUser( Request::fromGlobals(), $database ) === null, '改密后旧令牌应失效' );

		$newToken = Auth::login( 'testuser', 'newpass456' );
		assertTrue( is_string( $newToken ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $newToken;
		Auth::clearCurrentUser();
		assertTrue( Auth::resolveUser( Request::fromGlobals(), $database ) !== null );
	} finally {
		$_SERVER = $backupServer;
	}
} );

test( '密码修改：原密码错误返回 400', function (): void {
	$database = userProfileFixture()[0];
	$body     = userProfileDispatch(
		$database,
		'/api/action/user/update-password',
		'POST',
		7,
		array(
			'user' => array(
				'current_password'      => 'wrongpass',
				'password'              => 'newpass456',
				'password_confirmation' => 'newpass456',
			),
		)
	);

	assertSame( 400, $body['status'] );
	assertSame( 'invalid_current_password', $body['error']['code'] );
} );

test( '密码修改：两次输入不一致返回 422', function (): void {
	$database = userProfileFixture()[0];
	$body     = userProfileDispatch(
		$database,
		'/api/action/user/update-password',
		'POST',
		7,
		array(
			'user' => array(
				'current_password'      => 'oldpass123',
				'password'              => 'newpass456',
				'password_confirmation' => 'different',
			),
		)
	);

	assertSame( 422, $body['status'] );
} );

test( '单条用户查询：匿名 401，普通用户只能读自己，管理员可读任意用户', function (): void {
	$fixture  = userProfileFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];

	$medoo->insert( 'users', array(
		'ID'              => 8,
		'user_login'      => 'admin',
		'user_email'      => 'admin@example.com',
		'user_registered' => '2024-01-01 00:00:00',
		'display_name'    => 'Admin',
	) );
	$medoo->insert( 'usermeta', array(
		'user_id'    => 8,
		'meta_key'   => 'wp_capabilities',
		'meta_value' => serialize( array( 'administrator' => true ) ),
	) );
	$medoo->insert( 'users', array(
		'ID'              => 9,
		'user_login'      => 'other',
		'user_email'      => 'other@example.com',
		'user_registered' => '2024-01-01 00:00:00',
		'display_name'    => 'Other',
	) );
	$medoo->insert( 'usermeta', array(
		'user_id'    => 9,
		'meta_key'   => 'wp_capabilities',
		'meta_value' => serialize( array( 'author' => true ) ),
	) );

	$anonymous = userProfileDispatch( $database, '/api/query/user', 'GET', null, array( 'id' => '7' ) );
	assertSame( 401, $anonymous['status'] );
	assertSame( 'unauthorized', $anonymous['error']['code'] );

	$self = userProfileDispatch( $database, '/api/query/user', 'GET', 7, array( 'id' => '7' ) );
	assertSame( 200, $self['status'] );
	assertSame( 'test@example.com', $self['data']['user_email'] );

	$other = userProfileDispatch( $database, '/api/query/user', 'GET', 7, array( 'id' => '9' ) );
	assertSame( 403, $other['status'] );
	assertSame( 'forbidden', $other['error']['code'] );

	$admin = userProfileDispatch( $database, '/api/query/user', 'GET', 8, array( 'id' => '9' ) );
	assertSame( 200, $admin['status'] );
	assertSame( 'other@example.com', $admin['data']['user_email'] );

	$invalid = userProfileDispatch( $database, '/api/query/user', 'GET', 8, array( 'id' => 'abc' ) );
	assertSame( 400, $invalid['status'] );
	assertSame( 'invalid_user_id', $invalid['error']['code'] );
} );
