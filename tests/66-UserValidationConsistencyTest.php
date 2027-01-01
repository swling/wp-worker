<?php
declare( strict_types=1 );

use App\Auth\PasswordHash;
use App\Service\ServiceException;
use App\Service\UserService;

/**
 * 用户校验口径一致性：邮箱校验与登录名查重同为 422 并定位字段，
 * 改密动作复用统一密码校验，密码下限按 UTF-8 字符、上限按字节。
 */

test( '邮箱格式非法与已被占用均返回 422 并定位 user_email 字段', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];
	$service  = new UserService();

	foreach ( array(
		array( 'not-an-email', 'invalid_email' ),
		array( 'ALICE@EXAMPLE.COM', 'user_email_exists' ),
	) as $case ) {
		try {
			$service->create( array(
				'user_login' => 'emailcase',
				'password'   => 'pass12345',
				'user_email' => $case[0],
			) );
			assertTrue( false, '非法或占用邮箱应抛 422' );
		} catch ( ServiceException $e ) {
			assertSame( 422, $e->status );
			assertSame( $case[1], $e->errorCode );
			assertTrue( isset( $e->errors['user_email'] ) );
		}
	}

	try {
		UserService::checkLoginAvailable( 'alice' );
		assertTrue( false, '登录名占用应抛 422' );
	} catch ( ServiceException $e ) {
		assertSame( 422, $e->status );
		assertTrue( isset( $e->errors['user_login'] ) );
	}

	$medoo->insert( 'users', array(
		'ID'              => 90,
		'user_login'      => 'root',
		'user_pass'       => PasswordHash::hashPassword( 'rootpass123' ),
		'user_email'      => 'root@example.com',
		'user_registered' => '2024-01-01 00:00:00',
		'display_name'    => 'Root',
	) );
	$medoo->insert( 'usermeta', array(
		'user_id'    => 90,
		'meta_key'   => 'wp_capabilities',
		'meta_value' => serialize( array( 'administrator' => true ) ),
	) );

	$response = accountRecoveryDispatch( $database, '/api/action/admin/update-user', 'POST', 90, array(
		'user' => array( 'ID' => 7, 'user_email' => 'root@example.com' ),
	) );
	assertSame( 422, $response['status'] );
	assertSame( 'user_email_exists', $response['error']['code'] );
	assertTrue( isset( $response['error']['errors']['user_email'] ) );
} );

test( '改密动作复用统一密码校验，状态码、错误码与字段文案同注册一致', function (): void {
	$database = accountRecoveryFixture()[0];

	$confirmError = null;
	try {
		UserService::checkNewPassword( 'newpass456', 'different' );
	} catch ( ServiceException $e ) {
		$confirmError = $e;
	}
	assertTrue( $confirmError instanceof ServiceException );

	foreach ( array(
		array( 'short', 'short', 'password' ),
		array( str_repeat( 'a', 4097 ), str_repeat( 'a', 4097 ), 'password' ),
		array( 'newpass456', 'different', 'password_confirmation' ),
	) as $case ) {
		$response = accountRecoveryDispatch( $database, '/api/action/user/update-password', 'POST', 7, array(
			'user' => array(
				'current_password'      => 'oldpass123',
				'password'              => $case[0],
				'password_confirmation' => $case[1],
			),
		) );
		assertSame( 422, $response['status'] );
		assertSame( 'validation_failed', $response['error']['code'] );
		assertTrue( isset( $response['error']['errors'][ $case[2] ] ) );
	}

	assertSame(
		$confirmError->errors,
		accountRecoveryDispatch( $database, '/api/action/user/update-password', 'POST', 7, array(
			'user' => array(
				'current_password'      => 'oldpass123',
				'password'              => 'newpass456',
				'password_confirmation' => 'different',
			),
		) )['error']['errors']
	);
} );

test( '密码下限按 UTF-8 字符计，上限仍按字节计', function (): void {
	$database = accountRecoveryFixture()[0];

	UserService::checkNewPassword( '中文一二三四', '中文一二三四' );

	foreach ( array( '中文一二三', '中文' ) as $short ) {
		$response = accountRecoveryDispatch( $database, '/api/action/user/update-password', 'POST', 7, array(
			'user' => array(
				'current_password'      => 'oldpass123',
				'password'              => $short,
				'password_confirmation' => $short,
			),
		) );
		assertSame( 422, $response['status'] );
		assertSame( 'validation_failed', $response['error']['code'] );
		assertTrue( isset( $response['error']['errors']['password'] ) );
	}

	$tooLongBytes = str_repeat( '中', 1366 );
	assertSame( 4098, strlen( $tooLongBytes ) );
	$response = accountRecoveryDispatch( $database, '/api/action/user/update-password', 'POST', 7, array(
		'user' => array(
			'current_password'      => 'oldpass123',
			'password'              => $tooLongBytes,
			'password_confirmation' => $tooLongBytes,
		),
	) );
	assertSame( 422, $response['status'] );
	assertSame( 'validation_failed', $response['error']['code'] );
	assertTrue( isset( $response['error']['errors']['password'] ) );
} );

test( '更新用户的改密路径复用统一密码长度校验', function (): void {
	$fixture = accountRecoveryFixture();
	$medoo   = $fixture[1];
	$service = new UserService();
	$before  = $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) );

	foreach ( array( 'a', '中文一二三', str_repeat( 'a', 4097 ) ) as $password ) {
		try {
			$service->update( 7, array( 'password' => $password ) );
			assertTrue( false, '非法新密码应抛 422' );
		} catch ( ServiceException $e ) {
			assertSame( 422, $e->status );
			assertSame( 'validation_failed', $e->errorCode );
			assertTrue( isset( $e->errors['password'] ) );
		}
		assertSame( $before, $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) ) );
	}

	assertSame( 0, $service->update( 7, array( 'password' => '' ) ) );
	assertSame( $before, $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) ) );
	assertSame( 1, $service->update( 7, array( 'password' => '中文一二三四' ) ) );
} );
