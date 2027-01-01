<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Auth\DeviceBinding;
use App\Auth\PasswordHash;
use App\Auth\SessionVersion;
use App\Auth\Token;
use App\Cloud\Client\CloudClientAliyun;
use App\Cloud\Client\CloudClientAliyunROA;
use App\Cloud\Client\CloudClientBaiduBce;
use App\Cloud\Client\CloudClientQcloud;
use App\Config;
use App\DB\Database;
use App\DB\LoggedMedoo;
use App\DB\Table\Wpdb;
use App\Getway\CloudClientFactory;
use App\Getway\MailGetway;
use App\Getway\SmsGetway;
use App\Http\Request;
use App\SiteOptions;
use App\Router;
use App\Service\ServiceException;
use App\Verification\AuthCode;

/**
 * 注册、重置密码与配置约束回归：config 通道限制、用户名开关、双通道切换、云签名封装。
 */

/**
 * 建内存库：一名已存在的作者用户、注册开关与 wnd_auths 验证码表。
 *
 * @return array{Database, LoggedMedoo}
 */
function accountRecoveryFixture(): array {
	$values = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );

	$database = new Database( $config );
	$medoo    = $database->connection();
	resetCacheState();
	resetCacheState();

	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY AUTOINCREMENT, user_login TEXT, user_pass TEXT, user_nicename TEXT, user_email TEXT, user_url TEXT, user_registered TEXT, user_activation_key TEXT, user_status INTEGER DEFAULT 0, display_name TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_users ( ID INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, balance REAL DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT, option_value TEXT, autoload TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_auths ( ID INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, identifier TEXT, type TEXT, credential TEXT DEFAULT "", time INTEGER )' );

	$medoo->insert(
		'users',
		array(
			'ID'              => 7,
			'user_login'      => 'alice',
			'user_pass'       => PasswordHash::hashPassword( 'oldpass123' ),
			'user_nicename'   => 'alice',
			'user_email'      => 'alice@example.com',
			'user_registered' => '2024-01-01 00:00:00',
			'display_name'    => 'Alice',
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
	$medoo->insert( 'options', array( 'option_name' => 'users_can_register', 'option_value' => '1', 'autoload' => 'yes' ) );
	$medoo->insert( 'options', array( 'option_name' => 'wnd', 'option_value' => serialize( array( 'min_verification_interval' => 60 ) ), 'autoload' => 'yes' ) );

	$GLOBALS['wpdb'] = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	SiteOptions::reset();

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
function accountRecoveryDispatch( Database $database, string $path, string $method, ?int $userId, array $params = array() ): array {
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

/**
 * 覆盖插件配置数组并失效请求级缓存。
 *
 * @param LoggedMedoo $medoo 内存库连接
 * @param array<string, mixed> $values 要合并的配置键
 * @return void 无返回值
 */
function accountRecoveryConfig( LoggedMedoo $medoo, array $values ): void {
	$current = unserialize( (string) $medoo->get( 'options', 'option_value', array( 'option_name' => 'wnd' ) ) );
	$medoo->update(
		'options',
		array( 'option_value' => serialize( array_merge( is_array( $current ) ? $current : array(), $values ) ) ),
		array( 'option_name' => 'wnd' )
	);
	resetCacheState();
	SiteOptions::reset();
}

/**
 * 直接写入一条验证码记录，避免测试触发真实邮件或短信发送。
 *
 * @param LoggedMedoo $medoo 内存库连接
 * @param string $channel email 或 phone
 * @param string $device 邮箱或手机号
 * @param string $code 验证码
 * @param ?int $time 发送时间戳，默认当前
 * @param int $userId 关联用户 ID
 * @return void 无返回值
 */
function seedDeviceCode( LoggedMedoo $medoo, string $channel, string $device, string $code, ?int $time = null, int $userId = 0 ): void {
	$medoo->insert(
		'wnd_auths',
		array(
			'user_id'    => $userId,
			'identifier' => $device,
			'type'       => $channel,
			'credential' => $code,
			'time'       => $time ?? time(),
		)
	);
	resetCacheState();
}

test( '登录模块按注册开关与可用通道下发注册选项', function (): void {
	$fixture  = accountRecoveryFixture();
	$body     = accountRecoveryDispatch( $fixture[0], '/api/module/login', 'GET', null );
	$template = $body['data']['structure'] ?? '';

	assertSame( 200, $body['status'] );
	assertTrue( str_contains( $template, '"registrationEnabled":true' ) );
	assertTrue( str_contains( $template, "wkr_ajax_modal('user/register-form')" ) );

	$fixture[1]->update( 'options', array( 'option_value' => '0' ), array( 'option_name' => 'users_can_register' ) );
	resetCacheState();
	SiteOptions::reset();
	$closed = accountRecoveryDispatch( $fixture[0], '/api/module/login', 'GET', null );
	assertTrue( str_contains( $closed['data']['structure'], '"registrationEnabled":false' ) );

	$fixture[1]->update( 'options', array( 'option_value' => '1' ), array( 'option_name' => 'users_can_register' ) );
	accountRecoveryConfig( $fixture[1], array( 'disable_email_reg' => 1, 'enable_sms' => 0 ) );
	$noChannel = accountRecoveryDispatch( $fixture[0], '/api/module/login', 'GET', null );
	assertTrue( str_contains( $noChannel['data']['structure'], '"registrationEnabled":false' ) );
} );

test( '注册弹窗模块按 config 下发通道、默认通道与用户名字段开关', function (): void {
	$fixture = accountRecoveryFixture();
	$body    = accountRecoveryDispatch( $fixture[0], '/api/module/user/register-form', 'GET', null );

	assertSame( 200, $body['status'] );
	assertSame( 'html', $body['data']['type'] );
	assertTrue( str_contains( $body['data']['structure'], 'register-app' ) );
	assertTrue( str_contains( $body['data']['structure'], "wkr_action('auth/register'" ) );
	assertTrue( str_contains( $body['data']['structure'], "wkr_action('auth/send-code'" ) );
	assertTrue( str_contains( $body['data']['structure'], '"channels":["email"]' ) );
	assertTrue( str_contains( $body['data']['structure'], '"allowUsername":true' ) );
	assertTrue( str_contains( $body['data']['structure'], '"defaultChannel":"email"' ) );

	$loggedIn = accountRecoveryDispatch( $fixture[0], '/api/module/user/register-form', 'GET', 7 );
	assertSame( 403, $loggedIn['status'] );
	assertSame( 'already_logged_in', $loggedIn['error']['code'] );

	$fixture[1]->update( 'options', array( 'option_value' => '0' ), array( 'option_name' => 'users_can_register' ) );
	resetCacheState();
	SiteOptions::reset();
	$closed = accountRecoveryDispatch( $fixture[0], '/api/module/user/register-form', 'GET', null );
	assertSame( 403, $closed['status'] );
	assertSame( 'registration_closed', $closed['error']['code'] );

	$fixture[1]->update( 'options', array( 'option_value' => '1' ), array( 'option_name' => 'users_can_register' ) );
	accountRecoveryConfig( $fixture[1], array( 'disable_email_reg' => 1, 'enable_sms' => 1, 'disable_user_login' => 1 ) );
	$phoneOnly = accountRecoveryDispatch( $fixture[0], '/api/module/user/register-form', 'GET', null );
	assertSame( 200, $phoneOnly['status'] );
	assertTrue( str_contains( $phoneOnly['data']['structure'], '"channels":["phone"]' ) );
	assertTrue( str_contains( $phoneOnly['data']['structure'], '"allowUsername":false' ) );
	assertTrue( str_contains( $phoneOnly['data']['structure'], '"defaultChannel":"phone"' ) );

	accountRecoveryConfig( $fixture[1], array( 'disable_email_reg' => 0, 'enable_sms' => 1, 'disable_user_login' => 0 ) );
	$both = accountRecoveryDispatch( $fixture[0], '/api/module/user/register-form', 'GET', null );
	assertTrue( str_contains( $both['data']['structure'], '"channels":["email","phone"]' ) );
	assertTrue( str_contains( $both['data']['structure'], 'switchChannel' ) );

	accountRecoveryConfig( $fixture[1], array( 'disable_email_reg' => 1, 'enable_sms' => 0 ) );
	$none = accountRecoveryDispatch( $fixture[0], '/api/module/user/register-form', 'GET', null );
	assertSame( 403, $none['status'] );
	assertSame( 'registration_closed', $none['error']['code'] );
} );

test( '重置密码弹窗模块按短信开关下发双通道与登录用户已绑定设备', function (): void {
	$fixture = accountRecoveryFixture();
	$anon    = accountRecoveryDispatch( $fixture[0], '/api/module/user/reset-password-form', 'GET', null );

	assertSame( 200, $anon['status'] );
	assertTrue( str_contains( $anon['data']['structure'], 'reset-password-app' ) );
	assertTrue( str_contains( $anon['data']['structure'], "wkr_action('auth/reset-password'" ) );
	assertTrue( str_contains( $anon['data']['structure'], '"channels":["email"]' ) );

	$loggedIn = accountRecoveryDispatch( $fixture[0], '/api/module/user/reset-password-form', 'GET', 7 );
	assertSame( 200, $loggedIn['status'] );
	assertTrue( str_contains( $loggedIn['data']['structure'], '"email":"alice@example.com"' ) );

	accountRecoveryConfig( $fixture[1], array( 'enable_sms' => 1 ) );
	$anonBoth = accountRecoveryDispatch( $fixture[0], '/api/module/user/reset-password-form', 'GET', null );
	assertTrue( str_contains( $anonBoth['data']['structure'], '"channels":["email","phone"]' ) );

	// 登录用户未绑定手机时只下发已绑定的邮箱通道。
	$emailOnly = accountRecoveryDispatch( $fixture[0], '/api/module/user/reset-password-form', 'GET', 7 );
	assertTrue( str_contains( $emailOnly['data']['structure'], '"channels":["email"]' ) );

	seedDeviceCode( $fixture[1], 'phone', '13800138000', '111111', null, 7 );
	$both = accountRecoveryDispatch( $fixture[0], '/api/module/user/reset-password-form', 'GET', 7 );
	assertTrue( str_contains( $both['data']['structure'], '"channels":["email","phone"]' ) );
	assertTrue( str_contains( $both['data']['structure'], '"phone":"13800138000"' ) );
	assertTrue( str_contains( $both['data']['structure'], 'switchChannel' ) );
} );

test( '发码接口校验场景、通道配置与设备格式，拦截过频与不存在的账号', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];

	$badType = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'unknown',
		'device_type' => 'email',
		'device'      => 'new@example.com',
	) );
	assertSame( 422, $badType['status'] );

	$anonymousVerify = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'verify',
		'device_type' => 'email',
		'device'      => 'alice@example.com',
	) );
	assertSame( 401, $anonymousVerify['status'] );

	$badDeviceType = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'wechat',
		'device'      => 'new@example.com',
	) );
	assertSame( 422, $badDeviceType['status'] );

	$phoneClosed = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'phone',
		'device'      => '13800138000',
	) );
	assertSame( 403, $phoneClosed['status'] );
	assertSame( 'channel_disabled', $phoneClosed['error']['code'] );

	$badEmail = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'email',
		'device'      => 'invalid-email',
	) );
	assertSame( 422, $badEmail['status'] );

	$exists = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'email',
		'device'      => 'alice@example.com',
	) );
	assertSame( 422, $exists['status'] );
	assertSame( 'user_email_exists', $exists['error']['code'] );
	assertSame( '该邮箱已被注册', $exists['error']['errors']['user_email'] );

	$missing = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'reset_password',
		'device_type' => 'email',
		'device'      => 'nobody@example.com',
	) );
	assertSame( 400, $missing['status'] );
	assertSame( 'user_not_found', $missing['error']['code'] );

	seedDeviceCode( $fixture[1], 'email', 'new@example.com', '123456' );
	$frequent = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'email',
		'device'      => 'new@example.com',
	) );
	assertSame( 400, $frequent['status'] );
	assertSame( 'too_frequent', $frequent['error']['code'] );

	accountRecoveryConfig( $fixture[1], array( 'enable_sms' => 1, 'sms_template_r' => 'SMS_REG' ) );
	$badPhone = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'phone',
		'device'      => '12345',
	) );
	assertSame( 422, $badPhone['status'] );

	$phoneNoConfig = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'phone',
		'device'      => '13800138000',
	) );
	assertSame( 400, $phoneNoConfig['status'] );
	assertSame( 'sms_not_configured', $phoneNoConfig['error']['code'] );

	seedDeviceCode( $fixture[1], 'phone', '13800138000', '223344' );
	$phoneFrequent = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'phone',
		'device'      => '13800138000',
	) );
	assertSame( 400, $phoneFrequent['status'] );
	assertSame( 'too_frequent', $phoneFrequent['error']['code'] );

	accountRecoveryConfig( $fixture[1], array( 'disable_email_reg' => 1 ) );
	$emailForbidden = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'email',
		'device'      => 'new@example.com',
	) );
	assertSame( 403, $emailForbidden['status'] );
	assertSame( 'channel_disabled', $emailForbidden['error']['code'] );

	// 禁止邮箱注册不限制邮箱找回密码。
	seedDeviceCode( $fixture[1], 'email', 'alice@example.com', '999888', null, 7 );
	$emailReset = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'reset_password',
		'device_type' => 'email',
		'device'      => 'alice@example.com',
	) );
	assertSame( 400, $emailReset['status'] );
	assertSame( 'too_frequent', $emailReset['error']['code'] );
} );

test( '未配置发信时发码直接拒绝，且不写入验证码记录', function (): void {
	$fixture = accountRecoveryFixture();
	$body    = accountRecoveryDispatch( $fixture[0], '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'email',
		'device'      => 'new@example.com',
	) );

	assertSame( 400, $body['status'] );
	assertSame( 'email_not_configured', $body['error']['code'] );
	assertSame( null, $fixture[1]->get( 'wnd_auths', 'ID', array( 'identifier' => 'new@example.com', 'type' => 'email' ) ) );
} );

test( '邮箱注册成功：验码建号、author 角色、绑定设备、签发自动登录令牌并消费验证码', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	seedDeviceCode( $medoo, 'email', 'new@example.com', '654321' );

	$body = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, array(
		'device_type'          => 'email',
		'user_login'           => 'newbie',
		'user_email'           => 'new@example.com',
		'display_name'         => 'Newbie',
		'password'             => 'pass-newbie',
		'password_confirmation'=> 'pass-newbie',
		'auth_code'            => '654321',
	) );

	assertSame( 200, $body['status'] );
	assertTrue( $body['data']['ID'] > 0 );
	// 令牌只走 httpOnly cookie，不在响应体里暴露给同源脚本。
	assertFalse( isset( $body['data']['token'] ) );
	assertSame( 'newbie', $medoo->get( 'users', 'user_login', array( 'ID' => $body['data']['ID'] ) ) );
	assertSame( 'Newbie', $medoo->get( 'users', 'display_name', array( 'ID' => $body['data']['ID'] ) ) );
	$caps = unserialize( (string) $medoo->get( 'usermeta', 'meta_value', array( 'user_id' => $body['data']['ID'], 'meta_key' => 'wp_capabilities' ) ) );
	assertSame( array( 'author' => true ), $caps );
	assertTrue( Auth::login( 'new@example.com', 'pass-newbie' ) !== null );
	assertSame( $body['data']['ID'], (int) $medoo->get( 'wnd_auths', 'user_id', array( 'identifier' => 'new@example.com', 'type' => 'email' ) ) );
	assertSame( '', $medoo->get( 'wnd_auths', 'credential', array( 'identifier' => 'new@example.com', 'type' => 'email' ) ) );
} );

test( '注册角色取 WordPress default_role 选项，未声明角色回落 author', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];

	$cases = array(
		array( null, 'author', 2 ),
		array( 'editor', 'editor', 7 ),
		array( 'subscriber', 'author', 2 ),
		array( 'ghost', 'author', 2 ),
	);
	$index = 0;
	foreach ( $cases as $expect ) {
		$index += 1;
		if ( $expect[0] !== null ) {
			update_option( 'default_role', $expect[0] );
			SiteOptions::reset();
		}
		$email = 'role' . $index . '@example.com';
		seedDeviceCode( $medoo, 'email', $email, '556677' );

		$body = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, array(
			'device_type'           => 'email',
			'user_login'            => 'roleuser' . $index,
			'user_email'            => $email,
			'password'              => 'pass-role-' . $index,
			'password_confirmation' => 'pass-role-' . $index,
			'auth_code'             => '556677',
		) );
		assertSame( 200, $body['status'] );
		$userId = $body['data']['ID'];
		$caps   = unserialize( (string) $medoo->get( 'usermeta', 'meta_value', array( 'user_id' => $userId, 'meta_key' => 'wp_capabilities' ) ) );
		assertSame( array( $expect[1] => true ), $caps );
		assertSame( (string) $expect[2], (string) $medoo->get( 'usermeta', 'meta_value', array( 'user_id' => $userId, 'meta_key' => 'wp_user_level' ) ) );
	}
} );

test( '强制手机且禁止自定义用户名时：手机验证码建号并自动登录', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	accountRecoveryConfig( $medoo, array(
		'disable_email_reg'  => 1,
		'enable_sms'         => 1,
		'disable_user_login' => 1,
	) );
	seedDeviceCode( $medoo, 'phone', '13800138000', '654321' );

	$body = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, array(
		'device_type'          => 'phone',
		'phone'                => '13800138000',
		'user_login'           => 'ignored',
		'display_name'         => 'Mobile User',
		'password'             => 'pass-mobile',
		'password_confirmation'=> 'pass-mobile',
		'auth_code'            => '654321',
	) );

	assertSame( 200, $body['status'] );
	$userId = (int) $body['data']['ID'];
	assertTrue( $userId > 0 );
	$login = (string) $medoo->get( 'users', 'user_login', array( 'ID' => $userId ) );
	assertTrue( str_starts_with( $login, 'user_' ) );
	assertSame( '', (string) $medoo->get( 'users', 'user_email', array( 'ID' => $userId ) ) );
	assertSame( 'Mobile User', $medoo->get( 'users', 'display_name', array( 'ID' => $userId ) ) );
	assertSame( $userId, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'identifier' => '13800138000', 'type' => 'phone' ) ) );
	assertSame( '', $medoo->get( 'wnd_auths', 'credential', array( 'identifier' => '13800138000', 'type' => 'phone' ) ) );
	assertTrue( Auth::login( '13800138000', 'pass-mobile' ) !== null );
} );

test( '手机注册夹带他人邮箱时只按手机通道建号，不写入该邮箱', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	accountRecoveryConfig( $medoo, array( 'enable_sms' => 1, 'sms_template_r' => 'SMS_REG' ) );
	seedDeviceCode( $medoo, 'phone', '13800138000', '654321' );

	$body = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, array(
		'device_type'          => 'phone',
		'phone'                => '13800138000',
		'user_email'           => 'victim@example.com',
		'user_login'           => 'mobileuser',
		'password'             => 'pass-mobile',
		'password_confirmation'=> 'pass-mobile',
		'auth_code'            => '654321',
	) );

	assertSame( 200, $body['status'] );
	$userId = (int) $body['data']['ID'];
	assertSame( '', (string) $medoo->get( 'users', 'user_email', array( 'ID' => $userId ) ) );
	assertSame( $userId, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'identifier' => '13800138000', 'type' => 'phone' ) ) );
	assertFalse( (bool) $medoo->get( 'wnd_auths', 'identifier', array( 'identifier' => 'victim@example.com', 'type' => 'email' ) ) );
} );

test( '注册校验：通道限制、字段非法、验证码错误或过期均拒绝', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	$payload  = array(
		'device_type'          => 'email',
		'user_login'           => 'newbie',
		'user_email'           => 'new@example.com',
		'password'             => 'pass-newbie',
		'password_confirmation'=> 'pass-newbie',
		'auth_code'            => '654321',
	);

	$medoo->update( 'options', array( 'option_value' => '0' ), array( 'option_name' => 'users_can_register' ) );
	resetCacheState();
	SiteOptions::reset();
	$closed = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, $payload );
	assertSame( 403, $closed['status'] );
	assertSame( 'registration_closed', $closed['error']['code'] );

	$medoo->update( 'options', array( 'option_value' => '1' ), array( 'option_name' => 'users_can_register' ) );
	resetCacheState();
	SiteOptions::reset();
	$loggedIn = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', 7, $payload );
	assertSame( 403, $loggedIn['status'] );
	assertSame( 'already_logged_in', $loggedIn['error']['code'] );

	$invalid = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, array_merge( $payload, array( 'user_login' => '12' ) ) );
	assertSame( 422, $invalid['status'] );

	$numeric = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, array_merge( $payload, array( 'user_login' => '12345' ) ) );
	assertSame( 422, $numeric['status'] );

	$mismatch = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, array_merge( $payload, array( 'password_confirmation' => 'different' ) ) );
	assertSame( 422, $mismatch['status'] );

	accountRecoveryConfig( $medoo, array( 'disable_email_reg' => 1, 'enable_sms' => 1 ) );
	$emailForbidden = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, $payload );
	assertSame( 403, $emailForbidden['status'] );
	assertSame( 'channel_disabled', $emailForbidden['error']['code'] );

	accountRecoveryConfig( $medoo, array( 'disable_email_reg' => 0, 'enable_sms' => 0 ) );
	seedDeviceCode( $medoo, 'email', 'new@example.com', '654321', time() - 3601 );
	$expired = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, $payload );
	assertSame( 400, $expired['status'] );
	assertSame( 'auth_code_expired', $expired['error']['code'] );

	$medoo->update( 'wnd_auths', array( 'time' => time(), 'credential' => '000000' ), array( 'identifier' => 'new@example.com', 'type' => 'email' ) );
	resetCacheState();
	$wrong = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, $payload );
	assertSame( 400, $wrong['status'] );
	assertSame( 'auth_code_invalid', $wrong['error']['code'] );
} );

test( '邮箱重置密码：验码后写入新哈希，旧密码失效并消费验证码', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	$oldToken = Token::signToken( 7 );
	seedDeviceCode( $medoo, 'email', 'alice@example.com', '246810', null, 7 );

	$body = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, array(
		'device_type'          => 'email',
		'device'               => 'alice@example.com',
		'auth_code'            => '246810',
		'password'             => 'brandnew456',
		'password_confirmation'=> 'brandnew456',
	) );

	assertSame( 200, $body['status'] );
	assertSame( 7, $body['data']['ID'] );
	$hash = (string) $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) );
	assertTrue( Auth::verifyPassword( 'brandnew456', $hash ) );
	assertFalse( Auth::verifyPassword( 'oldpass123', $hash ) );
	assertSame( '', $medoo->get( 'wnd_auths', 'credential', array( 'identifier' => 'alice@example.com', 'type' => 'email' ) ) );
	assertTrue( SessionVersion::getCurrentVersion( 7 ) !== SessionVersion::DEFAULT_VERSION );

	$backupServer = $_SERVER;
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $oldToken;
	try {
		Auth::clearCurrentUser();
		assertTrue( Auth::resolveUser( Request::fromGlobals(), $database ) === null, '重置密码后旧令牌应失效' );

		$newToken = Auth::login( 'alice', 'brandnew456' );
		assertTrue( is_string( $newToken ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $newToken;
		Auth::clearCurrentUser();
		assertTrue( Auth::resolveUser( Request::fromGlobals(), $database ) !== null );
	} finally {
		$_SERVER = $backupServer;
	}
} );

test( '验证码未校验不得绑定用户，校验通过后原子消费不可重放', function (): void {
	$fixture = accountRecoveryFixture();
	$medoo   = $fixture[1];
	seedDeviceCode( $medoo, 'email', 'new@example.com', '112233', null, 0 );

	$service  = AuthCode::getInstance( 'email', 'new@example.com' );
	$service->setScenario( 'register' );
	$service->setCode( '112233' );

	try {
		$service->bindUser( 7 );
		assertTrue( false, '未验码时 bindUser 应拒绝' );
	} catch ( ServiceException $e ) {
		assertSame( 'auth_code_invalid', $e->errorCode );
	}

	$service->verify();
	assertSame( '', $medoo->get( 'wnd_auths', 'credential', array( 'identifier' => 'new@example.com', 'type' => 'email' ) ) );

	$replay = AuthCode::getInstance( 'email', 'new@example.com' );
	$replay->setScenario( 'register' );
	$replay->setCode( '112233' );

	try {
		$replay->verify();
		assertTrue( false, '已消费的验证码不应再次通过' );
	} catch ( ServiceException $e ) {
		assertSame( 'auth_code_missing', $e->errorCode );
	}
} );

test( '手机重置密码：按绑定手机验码改密，未绑定与禁用通道均拒绝', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	accountRecoveryConfig( $medoo, array( 'enable_sms' => 1 ) );
	seedDeviceCode( $medoo, 'phone', '13800138000', '135790', null, 7 );

	$body = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, array(
		'device_type'          => 'phone',
		'device'               => '13800138000',
		'auth_code'            => '135790',
		'password'             => 'phonebrandnew',
		'password_confirmation'=> 'phonebrandnew',
	) );
	assertSame( 200, $body['status'] );
	assertSame( 7, $body['data']['ID'] );
	assertTrue( Auth::verifyPassword( 'phonebrandnew', (string) $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) ) ) );
	assertSame( '', $medoo->get( 'wnd_auths', 'credential', array( 'identifier' => '13800138000', 'type' => 'phone' ) ) );

	$missing = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, array(
		'device_type'          => 'phone',
		'device'               => '13900139000',
		'auth_code'            => '135790',
		'password'             => 'phonebrandnew',
		'password_confirmation'=> 'phonebrandnew',
	) );
	assertSame( 400, $missing['status'] );
	assertSame( 'account_not_found', $missing['error']['code'] );

	accountRecoveryConfig( $medoo, array( 'enable_sms' => 0 ) );
	$disabled = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, array(
		'device_type'          => 'phone',
		'device'               => '13800138000',
		'auth_code'            => '135790',
		'password'             => 'phonebrandnew',
		'password_confirmation'=> 'phonebrandnew',
	) );
	assertSame( 403, $disabled['status'] );
	assertSame( 'channel_disabled', $disabled['error']['code'] );
} );

test( '重置密码：未注册邮箱、验证码错误与二次确认不一致均拒绝', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$payload  = array(
		'device_type'          => 'email',
		'device'               => 'alice@example.com',
		'auth_code'            => '246810',
		'password'             => 'brandnew456',
		'password_confirmation'=> 'brandnew456',
	);

	$missing = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, array_merge( $payload, array( 'device' => 'nobody@example.com' ) ) );
	assertSame( 400, $missing['status'] );
	assertSame( 'account_not_found', $missing['error']['code'] );

	$noCode = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, $payload );
	assertSame( 400, $noCode['status'] );
	assertSame( 'auth_code_missing', $noCode['error']['code'] );

	$mismatch = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, array_merge( $payload, array( 'password_confirmation' => 'other' ) ) );
	assertSame( 422, $mismatch['status'] );
} );

test( '云签名客户端工厂按配置选择阿里云与腾讯云实现', function (): void {
	$fixture = accountRecoveryFixture();
	assertFalse( CloudClientFactory::hasCredentials( 'Aliyun' ) );

	accountRecoveryConfig( $fixture[1], array(
		'aliyun_secretid'  => 'ak-test',
		'aliyun_secretkey' => 'sk-test',
		'tencent_secretid' => 'tid-test',
		'tencent_secretkey'=> 'tkey-test',
		'baidu_secretid'   => 'bid-test',
		'baidu_secretkey'  => 'bkey-test',
	) );
	assertTrue( CloudClientFactory::hasCredentials( 'Aliyun' ) );
	assertTrue( CloudClientFactory::hasCredentials( 'Qcloud' ) );
	assertTrue( CloudClientFactory::create( 'Aliyun' ) instanceof CloudClientAliyun );
	assertTrue( CloudClientFactory::create( 'AliyunROA' ) instanceof CloudClientAliyunROA );
	assertTrue( CloudClientFactory::create( 'Qcloud' ) instanceof CloudClientQcloud );
	assertTrue( CloudClientFactory::create( 'BaiduBce' ) instanceof CloudClientBaiduBce );
} );

test( 'wkr_cloud_client_access_info 可为指定服务商、产品与端点单独指定密钥', function (): void {
	$fixture = accountRecoveryFixture();
	accountRecoveryConfig( $fixture[1], array(
		'aliyun_secretid'   => 'ak-global',
		'aliyun_secretkey'  => 'sk-global',
		'aliyun_dm_account' => 'noreply@example.com',
		'sms_sp'            => 'Aliyun',
		'sms_sign'          => 'SIGN',
		'sms_template_r'    => 'SMS_REG',
	) );
	assertSame( 'ak-global', CloudClientFactory::getApiKey( 'Aliyun', 'DM' )['secret_id'] );

	$seen     = array();
	$override = static function ( array $accessInfo, string $provider, string $product, string $endpoint ) use ( &$seen ): array {
		$seen[] = array( $provider, $product, $endpoint );
		if ( $provider === 'Aliyun' && $product === 'DM' ) {
			return array( 'secret_id' => 'ak-dm', 'secret_key' => 'sk-dm' );
		}
		if ( $product === 'oss' && $endpoint === 'oss-cn-hangzhou.aliyuncs.com' ) {
			return array( 'secret_id' => 'ak-oss', 'secret_key' => 'sk-oss' );
		}

		return $accessInfo;
	};

	add_filter( 'wkr_cloud_client_access_info', $override, 10, 4 );
	try {
		assertSame( array( 'secret_id' => 'ak-dm', 'secret_key' => 'sk-dm' ), CloudClientFactory::getApiKey( 'Aliyun', 'DM' ) );
		assertSame( 'ak-global', CloudClientFactory::getApiKey( 'Aliyun', 'sms' )['secret_id'] );
		assertSame( array( 'secret_id' => 'ak-oss', 'secret_key' => 'sk-oss' ), CloudClientFactory::getApiKey( 'Aliyun', 'oss', 'oss-cn-hangzhou.aliyuncs.com' ) );
		assertTrue( CloudClientFactory::hasCredentials( 'Aliyun', 'DM' ) );
		assertTrue( ( new MailGetway() )->isConfigured() );
		assertTrue( ( new SmsGetway() )->isConfigured( 'SMS_REG' ) );
	} finally {
		remove_filter( 'wkr_cloud_client_access_info', $override, 10 );
	}

	assertContains( array( 'Aliyun', 'DM', '' ), $seen );
	assertContains( array( 'Aliyun', 'sms', '' ), $seen );
	assertContains( array( 'Aliyun', 'oss', 'oss-cn-hangzhou.aliyuncs.com' ), $seen );
} );

test( '过滤器提供的密钥可独立创建客户端，仅对指定产品生效', function (): void {
	$fixture = accountRecoveryFixture();
	$override = static fn ( array $accessInfo, string $provider, string $product ): array => $provider === 'Qcloud' && $product === 'sms'
		? array( 'secret_id' => 'tid-sms', 'secret_key' => 'tkey-sms' )
		: $accessInfo;

	add_filter( 'wkr_cloud_client_access_info', $override, 10, 4 );
	try {
		assertTrue( CloudClientFactory::hasCredentials( 'Qcloud', 'sms' ) );
		assertTrue( CloudClientFactory::create( 'Qcloud', 'sms' ) instanceof CloudClientQcloud );
		assertFalse( CloudClientFactory::hasCredentials( 'Qcloud', 'captcha' ) );
		$caught = null;
		try {
			CloudClientFactory::create( 'Qcloud', 'captcha' );
		} catch ( Exception $e ) {
			$caught = $e;
		}
		assertTrue( $caught instanceof Exception );
	} finally {
		remove_filter( 'wkr_cloud_client_access_info', $override, 10 );
	}
} );

test( '配置协议页面时注册弹窗下发协议链接，接口要求勾选协议', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	accountRecoveryConfig( $medoo, array( 'agreement' => 12 ) );

	$module = accountRecoveryDispatch( $database, '/api/module/user/register-form', 'GET', null );
	assertSame( 200, $module['status'] );
	assertTrue( str_contains( $module['data']['structure'], 'page_id=12' ) );
	assertTrue( str_contains( $module['data']['structure'], 'agreementUrl' ) );

	seedDeviceCode( $medoo, 'email', 'new@example.com', '654321' );
	$payload = array(
		'device_type'           => 'email',
		'user_login'            => 'newbie',
		'user_email'            => 'new@example.com',
		'password'              => 'pass-newbie',
		'password_confirmation' => 'pass-newbie',
		'auth_code'             => '654321',
	);

	$missing = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, $payload );
	assertSame( 422, $missing['status'] );
	assertTrue( isset( $missing['error']['errors']['agreement'] ) );

	$accepted = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, array_merge( $payload, array( 'agreement' => 1 ) ) );
	assertSame( 200, $accepted['status'] );
} );

test( '邮箱地址归一化小写，已登录发码须与账户绑定一致', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	$medoo->insert(
		'users',
		array(
			'ID'              => 8,
			'user_login'      => 'bob',
			'user_pass'       => PasswordHash::hashPassword( 'bobpass123' ),
			'user_nicename'   => 'bob',
			'user_email'      => 'bob@example.com',
			'user_registered' => '2024-01-01 00:00:00',
			'display_name'    => 'Bob',
		)
	);
	resetCacheState();
	seedDeviceCode( $medoo, 'email', 'alice@example.com', '999888' );

	// 注册时大小写变体视为已注册邮箱。
	$duplicate = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'email',
		'device'      => 'ALICE@EXAMPLE.COM',
	) );
	assertSame( 422, $duplicate['status'] );
	assertSame( 'user_email_exists', $duplicate['error']['code'] );
	assertSame( '该邮箱已被注册', $duplicate['error']['errors']['user_email'] );

	// 已登录用户不能借他人邮箱发找回码。
	$other = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', 7, array(
		'type'        => 'reset_password',
		'device_type' => 'email',
		'device'      => 'bob@example.com',
	) );
	assertSame( 400, $other['status'] );
	assertSame( 'device_not_bound', $other['error']['code'] );

	// 自身邮箱的大小写变体归一化后命中绑定，进入发码间隔判断。
	$own = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', 7, array(
		'type'        => 'reset_password',
		'device_type' => 'email',
		'device'      => 'Alice@Example.com',
	) );
	assertSame( 400, $own['status'] );
	assertSame( 'too_frequent', $own['error']['code'] );
} );

test( '手机验证码 600 秒后过期，比邮箱验证码更短', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	accountRecoveryConfig( $medoo, array( 'enable_sms' => 1 ) );
	seedDeviceCode( $medoo, 'phone', '13800138000', '654321', null, 7 );

	$payload = array(
		'device_type'           => 'phone',
		'device'                => '13800138000',
		'auth_code'             => '654321',
		'password'              => 'brandnew456',
		'password_confirmation' => 'brandnew456',
	);
	$medoo->update( 'wnd_auths', array( 'time' => time() - 599 ), array( 'identifier' => '13800138000', 'type' => 'phone' ) );
	resetCacheState();
	$stillValid = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, array_merge( $payload, array( 'auth_code' => '000000' ) ) );
	assertSame( 400, $stillValid['status'] );
	assertSame( 'auth_code_invalid', $stillValid['error']['code'] );

	$medoo->update( 'wnd_auths', array( 'time' => time() - 601 ), array( 'identifier' => '13800138000', 'type' => 'phone' ) );
	resetCacheState();
	$expired = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, $payload );
	assertSame( 400, $expired['status'] );
	assertSame( 'auth_code_expired', $expired['error']['code'] );
} );

test( '手机找回密码以库中该用户绑定的手机为权威验码身份', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	accountRecoveryConfig( $medoo, array( 'enable_sms' => 1 ) );
	seedDeviceCode( $medoo, 'phone', '13900139000', '111111', null, 7 );
	seedDeviceCode( $medoo, 'phone', '13800138000', '222222', null, 7 );

	$body = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, array(
		'device_type'           => 'phone',
		'device'                => '13800138000',
		'auth_code'             => '222222',
		'password'              => 'brandnew456',
		'password_confirmation' => 'brandnew456',
	) );
	assertSame( 400, $body['status'] );
	assertSame( 'account_not_bound', $body['error']['code'] );
} );

test( '跨通道越权：攻击者手机验证码不能重置受害者邮箱账号密码', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	accountRecoveryConfig( $medoo, array( 'enable_sms' => 1 ) );
	seedDeviceCode( $medoo, 'phone', '13900139000', '111111', null, 8 );

	$params = array(
		'device_type'           => 'email',
		'device'                => 'alice@example.com',
		'auth_code'             => '111111',
		'password'              => 'brandnew456',
		'password_confirmation' => 'brandnew456',
	);
	$body = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, $params );
	assertSame( 400, $body['status'] );
	assertSame( 'auth_code_missing', $body['error']['code'] );

	// 复现插件漏洞的字段组合：混入攻击者手机，不得改变邮箱通道的权威验码设备。
	$params['phone'] = '13900139000';
	$mixed = accountRecoveryDispatch( $database, '/api/action/auth/reset-password', 'POST', null, $params );
	assertSame( 400, $mixed['status'] );
	assertSame( 'auth_code_missing', $mixed['error']['code'] );

	$hash = (string) $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) );
	assertTrue( Auth::verifyPassword( 'oldpass123', $hash ) );
	assertFalse( Auth::verifyPassword( 'brandnew456', $hash ) );
} );

test( '短信服务商仅支持阿里云与腾讯云，其它已配置服务商不误发短信', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	accountRecoveryConfig( $fixture[1], array(
		'enable_sms'       => 1,
		'sms_sp'           => 'BaiduBce',
		'baidu_secretid'   => 'bid-test',
		'baidu_secretkey'  => 'bkey-test',
		'sms_sign'        => 'SIGN',
		'sms_template_r'   => 'SMS_REG',
	) );

	$body = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'phone',
		'device'      => '13700137000',
	) );
	assertSame( 400, $body['status'] );
	assertSame( 'sms_not_configured', $body['error']['code'] );
} );

/**
 * 建一个尚未绑定邮箱或手机的用户，用于首次绑定测试。
 *
 * @param LoggedMedoo $medoo 内存库连接
 * @param int $userId 用户 ID
 * @param string $login 登录名
 * @return void 无返回值
 */
function seedUnboundUser( LoggedMedoo $medoo, int $userId, string $login ): void {
	$medoo->insert(
		'users',
		array(
			'ID'              => $userId,
			'user_login'      => $login,
			'user_pass'       => PasswordHash::hashPassword( 'unboundpass' ),
			'user_nicename'   => $login,
			'user_email'      => '',
			'user_registered' => '2024-01-01 00:00:00',
			'display_name'    => $login,
		)
	);
	$medoo->insert(
		'usermeta',
		array(
			'user_id'    => $userId,
			'meta_key'   => 'wp_capabilities',
			'meta_value' => serialize( array( 'author' => true ) ),
		)
	);
	$medoo->insert( 'wnd_users', array( 'user_id' => $userId ) );
	resetCacheState();
}

test( '绑定场景发码跳过当前账户归属核对，拒绝已注册设备与匿名请求', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];

	$anonymous = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'bind',
		'device_type' => 'email',
		'device'      => 'newdevice@example.com',
	) );
	assertSame( 401, $anonymous['status'] );

	// 新设备尚未绑定且未配置邮件服务，准入通过后到达投递阶段报 email_not_configured。
	$newDevice = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', 7, array(
		'type'        => 'bind',
		'device_type' => 'email',
		'device'      => 'newdevice@example.com',
	) );
	assertSame( 400, $newDevice['status'] );
	assertSame( 'email_not_configured', $newDevice['error']['code'] );

	$bound = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', 7, array(
		'type'        => 'bind',
		'device_type' => 'email',
		'device'      => 'alice@example.com',
	) );
	assertSame( 422, $bound['status'] );
	assertSame( 'user_email_exists', $bound['error']['code'] );
	assertSame( '该邮箱已被注册', $bound['error']['errors']['user_email'] );
} );

test( '首次绑定邮箱免当前密码，验码后写入权威绑定并消费验证码', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	seedUnboundUser( $medoo, 8, 'bob' );
	seedDeviceCode( $medoo, 'email', 'bob@example.com', '445566' );

	$wrong = accountRecoveryDispatch( $database, '/api/action/auth/bind-account', 'POST', 8, array(
		'device_type' => 'email',
		'device'      => 'bob@example.com',
		'auth_code'   => '000000',
	) );
	assertSame( 400, $wrong['status'] );
	assertSame( 'auth_code_invalid', $wrong['error']['code'] );

	$bound = accountRecoveryDispatch( $database, '/api/action/auth/bind-account', 'POST', 8, array(
		'device_type' => 'email',
		'device'      => 'bob@example.com',
		'auth_code'   => '445566',
	) );
	assertSame( 200, $bound['status'] );
	assertSame( 'bob@example.com', $medoo->get( 'users', 'user_email', array( 'ID' => 8 ) ) );
	assertSame( 8, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'email', 'identifier' => 'bob@example.com' ) ) );
	assertSame( '', $medoo->get( 'wnd_auths', 'credential', array( 'type' => 'email', 'identifier' => 'bob@example.com' ) ) );

	$replay = accountRecoveryDispatch( $database, '/api/action/auth/bind-account', 'POST', 8, array(
		'device_type' => 'email',
		'device'      => 'bob@example.com',
		'auth_code'   => '445566',
		'password'    => 'unboundpass',
	) );
	assertSame( 422, $replay['status'] );
	assertSame( 'user_email_exists', $replay['error']['code'] );
	assertSame( '该邮箱已被注册', $replay['error']['errors']['user_email'] );
} );

test( '更换绑定邮箱须校验当前密码，成功后旧邮箱解绑', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	seedDeviceCode( $medoo, 'email', 'fresh@example.com', '334455' );

	$noPassword = accountRecoveryDispatch( $database, '/api/action/auth/bind-account', 'POST', 7, array(
		'device_type' => 'email',
		'device'      => 'fresh@example.com',
		'auth_code'   => '334455',
	) );
	assertSame( 400, $noPassword['status'] );
	assertSame( 'invalid_current_password', $noPassword['error']['code'] );

	$changed = accountRecoveryDispatch( $database, '/api/action/auth/bind-account', 'POST', 7, array(
		'device_type' => 'email',
		'device'      => 'fresh@example.com',
		'auth_code'   => '334455',
		'password'    => 'oldpass123',
	) );
	assertSame( 200, $changed['status'] );
	assertSame( 'fresh@example.com', $medoo->get( 'users', 'user_email', array( 'ID' => 7 ) ) );
	assertSame( null, $medoo->get( 'wnd_auths', 'ID', array( 'type' => 'email', 'identifier' => 'alice@example.com' ) ) );
	assertSame( 7, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'email', 'identifier' => 'fresh@example.com' ) ) );

	$oldAccount = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'reset_password',
		'device_type' => 'email',
		'device'      => 'alice@example.com',
	) );
	assertSame( 400, $oldAccount['status'] );
	assertSame( 'user_not_found', $oldAccount['error']['code'] );
} );

test( '通用 verify 场景只允许验证当前账户已绑定设备，验码通过即消费', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	seedUnboundUser( $medoo, 8, 'bob' );

	$other = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', 7, array(
		'type'        => 'verify',
		'device_type' => 'email',
		'device'      => 'bob@example.com',
	) );
	assertSame( 400, $other['status'] );
	assertSame( 'device_not_bound', $other['error']['code'] );

	$own = accountRecoveryDispatch( $database, '/api/action/auth/send-code', 'POST', 7, array(
		'type'        => 'verify',
		'device_type' => 'email',
		'device'      => 'alice@example.com',
	) );
	assertSame( 400, $own['status'] );
	assertSame( 'email_not_configured', $own['error']['code'] );

	$code = '556677';
	seedDeviceCode( $medoo, 'email', 'alice@example.com', $code );

	$wrongUser = AuthCode::getInstance( 'email', 'alice@example.com' );
	$wrongUser->setScenario( 'verify' );
	$wrongUser->setCurrentUserId( 8 );
	$wrongUser->setCode( $code );
	try {
		$wrongUser->verify();
		assertTrue( false, '他人设备不得验码' );
	} catch ( ServiceException $e ) {
		assertSame( 'device_not_bound', $e->errorCode );
	}

	$ownCode = AuthCode::getInstance( 'email', 'alice@example.com' );
	$ownCode->setScenario( 'verify' );
	$ownCode->setCurrentUserId( 7 );
	$ownCode->setCode( $code );
	$ownCode->verify();
	assertSame( '', $medoo->get( 'wnd_auths', 'credential', array( 'type' => 'email', 'identifier' => 'alice@example.com' ) ) );

	$replay = AuthCode::getInstance( 'email', 'alice@example.com' );
	$replay->setScenario( 'verify' );
	$replay->setCurrentUserId( 7 );
	$replay->setCode( $code );
	try {
		$replay->verify();
		assertTrue( false, '验证码不可重放' );
	} catch ( ServiceException $e ) {
		assertSame( 'auth_code_missing', $e->errorCode );
	}
} );

test( '绑定模块按当前账户已绑定设备决定是否要求当前密码', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	seedUnboundUser( $medoo, 8, 'bob' );

	$anonymous = accountRecoveryDispatch( $database, '/api/module/user/bind-account-form', 'GET', null );
	assertSame( 401, $anonymous['status'] );

	$bound = accountRecoveryDispatch( $database, '/api/module/user/bind-account-form', 'GET', 7 );
	assertSame( 200, $bound['status'] );
	assertTrue( str_contains( $bound['data']['structure'], '"boundDevice":"alice@example.com"' ) );
	assertTrue( str_contains( $bound['data']['structure'], '"needPassword":true' ) );

	$unbound = accountRecoveryDispatch( $database, '/api/module/user/bind-account-form', 'GET', 8 );
	assertSame( 200, $unbound['status'] );
	assertTrue( str_contains( $unbound['data']['structure'], '"boundDevice":""' ) );
	assertTrue( str_contains( $unbound['data']['structure'], '"needPassword":false' ) );
} );

test( '手机通道首次绑定与换绑：首次免当前密码，换绑须校验当前密码', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	seedUnboundUser( $medoo, 8, 'bob' );
	accountRecoveryConfig( $medoo, array( 'enable_sms' => 1, 'sms_template_v' => 'SMS_VERIFY' ) );
	seedDeviceCode( $medoo, 'phone', '13800138000', '667788' );

	$first = accountRecoveryDispatch( $database, '/api/action/auth/bind-account', 'POST', 8, array(
		'device_type' => 'phone',
		'device'      => '13800138000',
		'auth_code'   => '667788',
	) );
	assertSame( 200, $first['status'] );
	assertSame( 8, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'phone', 'identifier' => '13800138000' ) ) );

	seedDeviceCode( $medoo, 'phone', '13900139000', '998877' );
	$noPassword = accountRecoveryDispatch( $database, '/api/action/auth/bind-account', 'POST', 8, array(
		'device_type' => 'phone',
		'device'      => '13900139000',
		'auth_code'   => '998877',
	) );
	assertSame( 400, $noPassword['status'] );
	assertSame( 'invalid_current_password', $noPassword['error']['code'] );

	$changed = accountRecoveryDispatch( $database, '/api/action/auth/bind-account', 'POST', 8, array(
		'device_type' => 'phone',
		'device'      => '13900139000',
		'auth_code'   => '998877',
		'password'    => 'unboundpass',
	) );
	assertSame( 200, $changed['status'] );
	assertSame( null, $medoo->get( 'wnd_auths', 'ID', array( 'type' => 'phone', 'identifier' => '13800138000' ) ) );
	assertSame( 8, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'phone', 'identifier' => '13900139000' ) ) );
} );

test( '注册与绑定均按归一化设备写入用户表与 wnd_auths', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	seedDeviceCode( $medoo, 'email', 'carol@example.com', '112233' );

	$registered = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, array(
		'device_type'          => 'email',
		'user_login'           => 'normalized',
		'user_email'           => '  Carol@Example.COM  ',
		'password'             => 'pass-normalized',
		'password_confirmation'=> 'pass-normalized',
		'auth_code'            => '112233',
	) );
	assertSame( 200, $registered['status'] );
	$userId = (int) $registered['data']['ID'];
	assertSame( 'carol@example.com', $medoo->get( 'users', 'user_email', array( 'ID' => $userId ) ) );
	assertSame( $userId, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'email', 'identifier' => 'carol@example.com' ) ) );

	seedUnboundUser( $medoo, 9, 'dave' );
	seedDeviceCode( $medoo, 'email', 'dave@example.com', '445566' );
	$bound = accountRecoveryDispatch( $database, '/api/action/auth/bind-account', 'POST', 9, array(
		'device_type' => 'email',
		'device'      => '  Dave@Example.COM  ',
		'auth_code'   => '445566',
	) );
	assertSame( 200, $bound['status'] );
	assertSame( 'dave@example.com', $medoo->get( 'users', 'user_email', array( 'ID' => 9 ) ) );
	assertSame( 9, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'email', 'identifier' => 'dave@example.com' ) ) );
	assertSame( null, $medoo->get( 'wnd_auths', 'ID', array( 'type' => 'email', 'identifier' => '  Dave@Example.COM  ' ) ) );
} );

test( 'bindUser 仅允许注册场景已验码实例调用', function (): void {
	$fixture = accountRecoveryFixture();
	$medoo   = $fixture[1];
	seedDeviceCode( $medoo, 'email', 'alice@example.com', '778899' );

	$authCode = AuthCode::getInstance( 'email', 'alice@example.com' );
	$authCode->setScenario( 'verify' );
	$authCode->setCurrentUserId( 7 );
	$authCode->setCode( '778899' );
	$authCode->verify();

	try {
		$authCode->bindUser( 7 );
		assertTrue( false, '非 register 场景不得调用 bindUser' );
	} catch ( ServiceException $e ) {
		assertSame( 'auth_code_invalid', $e->errorCode );
	}
} );

test( '复用窗口内投递失败恢复原验证码与原发送时间', function (): void {
	$fixture = accountRecoveryFixture();
	$medoo   = $fixture[1];
	$sentAt  = time() - 120;
	seedDeviceCode( $medoo, 'email', 'reuse@example.com', '654321', $sentAt );

	$body = accountRecoveryDispatch( $fixture[0], '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'register',
		'device_type' => 'email',
		'device'      => 'reuse@example.com',
	) );
	assertSame( 400, $body['status'] );
	assertSame( 'email_not_configured', $body['error']['code'] );

	$record = $medoo->get( 'wnd_auths', array( 'credential', 'time' ), array( 'type' => 'email', 'identifier' => 'reuse@example.com' ) );
	assertSame( '654321', (string) $record['credential'] );
	assertSame( $sentAt, (int) $record['time'] );
} );

test( '验证码记录写入失败时不发起投递', function (): void {
	$fixture = accountRecoveryFixture();
	accountRecoveryConfig( $fixture[1], array(
		'aliyun_dm_account' => 'noreply@example.com',
		'aliyun_secretid'   => 'ak-dm',
		'aliyun_secretkey'  => 'sk-dm',
	) );

	$deliveryAttempted = false;
	$spy               = static function ( array $accessInfo ) use ( &$deliveryAttempted ): array {
		$deliveryAttempted = true;

		return $accessInfo;
	};
	$blockInsert = static fn ( array $data ): array => array();

	add_filter( 'wkr_cloud_client_access_info', $spy );
	add_filter( 'wkr_auth_insert_data', $blockInsert );
	try {
		$body = accountRecoveryDispatch( $fixture[0], '/api/action/auth/send-code', 'POST', null, array(
			'type'        => 'register',
			'device_type' => 'email',
			'device'      => 'blocked@example.com',
		) );
	} finally {
		remove_filter( 'wkr_cloud_client_access_info', $spy );
		remove_filter( 'wkr_auth_insert_data', $blockInsert );
	}

	assertSame( 400, $body['status'] );
	assertSame( 'db_write_failed', $body['error']['code'] );
	assertSame( false, $deliveryAttempted );
} );

test( '无效用户 ID 的设备行不视为已绑定账号', function (): void {
	$fixture = accountRecoveryFixture();
	$medoo   = $fixture[1];
	$medoo->insert(
		'users',
		array(
			'ID'         => 0,
			'user_login' => 'ghost',
			'user_email' => 'ghost@example.com',
		)
	);
	resetCacheState();

	$body = accountRecoveryDispatch( $fixture[0], '/api/action/auth/send-code', 'POST', null, array(
		'type'        => 'reset_password',
		'device_type' => 'email',
		'device'      => 'ghost@example.com',
	) );
	assertSame( 400, $body['status'] );
	assertSame( 'user_not_found', $body['error']['code'] );
} );

test( '注册用户名重复时返回字段错误且不消费验证码', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	seedDeviceCode( $medoo, 'email', 'fresh@example.com', '112233' );

	$params = array(
		'device_type'          => 'email',
		'user_login'           => 'alice',
		'user_email'           => 'fresh@example.com',
		'password'             => 'pass123456',
		'password_confirmation'=> 'pass123456',
		'auth_code'            => '112233',
	);
	$duplicate = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, $params );
	assertSame( 422, $duplicate['status'] );
	assertSame( 'user_login_exists', $duplicate['error']['code'] );
	assertSame( '用户名已存在', $duplicate['error']['errors']['user_login'] );
	assertSame( '112233', $medoo->get( 'wnd_auths', 'credential', array( 'type' => 'email', 'identifier' => 'fresh@example.com' ) ) );

	$params['user_login'] = 'newuser';
	$registered = accountRecoveryDispatch( $database, '/api/action/auth/register', 'POST', null, $params );
	assertSame( 200, $registered['status'] );
	assertSame( '', $medoo->get( 'wnd_auths', 'credential', array( 'type' => 'email', 'identifier' => 'fresh@example.com' ) ) );
} );

test( '管理员改邮箱同步 wnd_auths 绑定，旧邮箱释放且新邮箱归属正确', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];

	$medoo->insert(
		'users',
		array(
			'ID'              => 90,
			'user_login'      => 'root',
			'user_pass'       => PasswordHash::hashPassword( 'rootpass123' ),
			'user_email'      => 'root@example.com',
			'user_registered' => '2024-01-01 00:00:00',
			'display_name'    => 'Root',
		)
	);
	$medoo->insert(
		'usermeta',
		array(
			'user_id'    => 90,
			'meta_key'   => 'wp_capabilities',
			'meta_value' => serialize( array( 'administrator' => true ) ),
		)
	);
	$medoo->insert(
		'wnd_auths',
		array(
			'user_id'    => 7,
			'identifier' => 'alice@example.com',
			'type'       => 'email',
			'credential' => '',
			'time'       => time(),
		)
	);

	$changed = accountRecoveryDispatch( $database, '/api/action/admin/update-user', 'POST', 90, array(
		'user' => array( 'ID' => 7, 'user_email' => 'admin.new@example.com' ),
	) );
	assertSame( 200, $changed['status'] );
	assertSame( 'admin.new@example.com', $medoo->get( 'users', 'user_email', array( 'ID' => 7 ) ) );
	assertSame( null, $medoo->get( 'wnd_auths', 'ID', array( 'type' => 'email', 'identifier' => 'alice@example.com' ) ) );
	assertSame( 7, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'email', 'identifier' => 'admin.new@example.com' ) ) );
	assertSame( '', $medoo->get( 'wnd_auths', 'credential', array( 'type' => 'email', 'identifier' => 'admin.new@example.com' ) ) );

	$byOld = DeviceBinding::findUserByDevice( 'email', 'alice@example.com' );
	assertSame( null, $byOld );
	$byNew = DeviceBinding::findUserByDevice( 'email', 'admin.new@example.com' );
	assertSame( 7, (int) ( $byNew['ID'] ?? 0 ) );
} );
