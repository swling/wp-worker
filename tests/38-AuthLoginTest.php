<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\DB\RequestRowCache;

/**
 * 账号登录：用户名/邮箱零回归，手机号经 wnd_auths 的 phone 绑定反查用户。
 */

/** 建内存库：users 两个不同密码的用户，wnd_auths 给 user 8 绑手机号。 */
function authLoginFixture(): Database {
	$values               = fixtureConfig();
	$values['db']['type'] = 'sqlite';
	$values['db']['database'] = ':memory:';

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );

	$database        = new Database( $config );
	$GLOBALS['wpdb'] = $database->wpdb();
	RequestRowCache::reset();
	$medoo = $database->connection();
	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY, user_login TEXT, user_email TEXT, user_pass TEXT DEFAULT "" )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_auths ( ID INTEGER PRIMARY KEY, user_id INTEGER, identifier TEXT, type TEXT, credential TEXT DEFAULT "", time INTEGER )' );

	$medoo->insert(
		'users',
		array(
			'ID'         => 7,
			'user_login' => 'alice',
			'user_email' => 'alice@example.com',
			'user_pass'  => password_hash( 'pass-alice', PASSWORD_BCRYPT ),
		)
	);
	$medoo->insert(
		'users',
		array(
			'ID'         => 8,
			'user_login' => 'bob',
			'user_email' => 'bob@example.com',
			'user_pass'  => password_hash( 'pass-bob', PASSWORD_BCRYPT ),
		)
	);
	// credential 故意写与用户密码不符的值，验证密码校验只认 users 表哈希。
	$medoo->insert(
		'wnd_auths',
		array(
			'user_id'    => 8,
			'identifier' => '13800138000',
			'type'       => 'phone',
			'credential' => 'not-a-password',
			'time'       => 1700000000,
		)
	);

	return $database;
}

test( '用户名与邮箱登录仍可用', static function (): void {
	$database = authLoginFixture();

	assertTrue( Auth::login( 'alice', 'pass-alice' ) !== null );
	assertTrue( Auth::login( 'bob@example.com', 'pass-bob' ) !== null );
} );

test( '手机号反查到绑定用户并按 users 表密码校验', static function (): void {
	$database = authLoginFixture();

	// 反查到 user 8：只有 pass-bob 能通过，pass-alice 属于另一用户。
	assertTrue( Auth::login( '13800138000', 'pass-bob' ) !== null );
	assertTrue( Auth::login( '13800138000', 'pass-alice' ) === null );
} );

test( '未绑定手机号与错误密码按凭据失败返回 null', static function (): void {
	$database = authLoginFixture();

	assertTrue( Auth::login( '13900139000', 'pass-bob' ) === null );
	assertTrue( Auth::login( '13800138000', 'wrong' ) === null );
} );

test( '非手机号格式不查绑定，避免任意登录名命中 wnd_auths', static function (): void {
	$database = authLoginFixture();
	$database->connection()->insert(
		'wnd_auths',
		array(
			'user_id'    => 7,
			'identifier' => 'alice-phone-alias',
			'type'       => 'phone',
			'credential' => '',
			'time'       => 1700000000,
		)
	);

	assertTrue( Auth::login( 'alice-phone-alias', 'pass-alice' ) === null );
} );

test( '手机号格式边界：仅 1 开头且第二位 3-9 的 11 位数字参与反查', static function (): void {
	$database = authLoginFixture();
	$medoo    = $database->connection();
	$medoo->insert(
		'wnd_auths',
		array(
			'user_id'    => 7,
			'identifier' => '12800128000',
			'type'       => 'phone',
			'credential' => '',
			'time'       => 1700000000,
		)
	);

	// 128 不符合手机号正则，即使存在绑定也不反查。
	assertTrue( Auth::login( '12800128000', 'pass-alice' ) === null );
	// 138 命中绑定，说明格式判断没有误伤正常手机号。
	assertTrue( Auth::login( '13800138000', 'pass-bob' ) !== null );
} );
