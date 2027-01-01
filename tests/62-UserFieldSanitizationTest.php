<?php
declare( strict_types=1 );

use App\Auth\PasswordHash;
use App\Auth\RegistrationPolicy;
use App\DB\Table\Users;
use App\Service\ServiceException;
use App\Service\UserFields;
use App\Service\UserService;
use App\Verification\AuthCodePolicy;

/**
 * 用户核心字段的清洗与列宽口径：登录名、别名、邮箱、主页与显示名在所有写入入口统一收口，
 * 不改变写库顺序、权限与业务流程。
 */

test( '登录名清洗去标签、脚本、百分号编码、实体与非法字符', function (): void {
	assertSame( 'A B', UserFields::sanitizeLogin( "  <script>bad</script><b>A  B</b>%20&amp;!中  " ) );

	$medoo  = accountRecoveryFixture()[1];
	$userId = ( new UserService() )->create( array( 'user_login' => '<i>Alice</i>  Smith', 'password' => 'pass12345' ) );
	$user   = ( new Users() )->get( $userId );
	assertSame( 'Alice Smith', $user['user_login'] );
	assertSame( 'alice-smith', $user['user_nicename'] );
	assertSame( 'Alice Smith', $user['display_name'] );
	assertSame( null, $medoo->get( 'users', 'ID', array( 'user_login' => '<i>Alice</i>  Smith' ) ) );
} );

test( '登录名超 60 字符与注册清洗查重口径一致', function (): void {
	try {
		UserFields::sanitizeLogin( str_repeat( 'a', 61 ) );
		assertTrue( false, '超长登录名应抛 422' );
	} catch ( ServiceException $e ) {
		assertSame( 422, $e->status );
		assertTrue( isset( $e->errors['user_login'] ) );
	}

	accountRecoveryFixture();
	assertSame( 'alice', RegistrationPolicy::resolveUsername( '<b> alice </b>' ) );
} );

test( '别名派生按 50 字符截断，显式别名做 URL-safe 清洗与限长', function (): void {
	accountRecoveryFixture();
	$service = new UserService();
	$users   = new Users();

	$longId = $service->create( array( 'user_login' => str_repeat( 'a', 60 ), 'password' => 'pass12345' ) );
	assertSame( 60, strlen( $users->get( $longId )['user_login'] ) );
	assertSame( 50, strlen( $users->get( $longId )['user_nicename'] ) );

	$aliasId = $service->create( array( 'user_login' => 'aliasuser', 'user_nicename' => ' 中文 <b>My  Name</b>  ', 'password' => 'pass12345' ) );
	assertSame( 'my-name', $users->get( $aliasId )['user_nicename'] );

	assertThrows(
		ServiceException::class,
		static function () use ( $service ): void {
			$service->create( array( 'user_login' => 'longalias', 'user_nicename' => str_repeat( 'x', 51 ), 'password' => 'pass12345' ) );
		}
	);
} );

test( '邮箱小写与 100 字符上限在各写入口一致', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	$service  = new UserService();

	$longEmail = str_repeat( 'a', 90 ) . '@example.com';
	assertThrows( ServiceException::class, static function () use ( $service, $longEmail ): void {
		$service->create( array( 'user_login' => 'longmail', 'user_email' => $longEmail, 'password' => 'pass12345' ) );
	} );
	assertThrows( ServiceException::class, static function () use ( $longEmail ): void {
		AuthCodePolicy::normalizeDevice( 'email', $longEmail );
	} );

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

	$response = accountRecoveryDispatch( $database, '/api/action/admin/update-user', 'POST', 90, array(
		'user' => array( 'ID' => 7, 'user_email' => 'Admin.New@Example.COM' ),
	) );
	assertSame( 200, $response['status'] );
	assertSame( 'admin.new@example.com', $medoo->get( 'users', 'user_email', array( 'ID' => 7 ) ) );
	assertSame( 7, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'email', 'identifier' => 'admin.new@example.com' ) ) );
	assertSame( null, $medoo->get( 'wnd_auths', 'ID', array( 'type' => 'email', 'identifier' => 'alice@example.com' ) ) );
} );

test( '主页限 http(s) 与 100 字符，显示名按 UTF-8 字符限 250', function (): void {
	accountRecoveryFixture();
	$service = new UserService();
	$users   = new Users();

	assertThrows( ServiceException::class, static function () use ( $service ): void {
		$service->update( 7, array( 'user_url' => 'javascript:alert(1)' ) );
	} );
	assertThrows( ServiceException::class, static function () use ( $service ): void {
		$service->update( 7, array( 'user_url' => 'https://example.com/' . str_repeat( 'a', 100 ) ) );
	} );

	$service->update( 7, array( 'user_url' => 'https://example.com', 'display_name' => str_repeat( '中', 250 ) ) );
	assertSame( 'https://example.com', $users->get( 7 )['user_url'] );
	assertSame( str_repeat( '中', 250 ), $users->get( 7 )['display_name'] );

	assertThrows( ServiceException::class, static function () use ( $service ): void {
		$service->update( 7, array( 'display_name' => str_repeat( '中', 251 ) ) );
	} );
} );
