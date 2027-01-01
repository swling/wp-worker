<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Auth\PasswordHash;
use App\Service\ServiceException;
use App\Service\UserService;

/**
 * 空密码不得建号：没有激活或重置闭环时，空 user_pass 会造出永不可登录的账号。
 */

test( '建号缺密码、空密码、纯空白、过短与超长均抛 422 且不落库', function (): void {
	$medoo   = accountRecoveryFixture()[1];
	$service = new UserService();
	$cases   = array(
		array( 'missing', array() ),
		array( 'empty', array( 'password' => '' ) ),
		array( 'blank', array( 'password' => '   ' ) ),
		array( 'short', array( 'password' => '12345' ) ),
		array( 'toolong', array( 'password' => str_repeat( 'a', PasswordHash::MAX_PASSWORD_BYTES + 1 ) ) ),
	);

	foreach ( $cases as $index => $case ) {
		$login = 'nopass-' . $index;
		try {
			$service->create( array_merge( array( 'user_login' => $login ), $case[1] ) );
			assertTrue( false, $case[0] . ' 应抛 422' );
		} catch ( ServiceException $e ) {
			assertSame( 422, $e->status );
			assertTrue( isset( $e->errors['password'] ) );
		}
		assertSame( null, $medoo->get( 'users', 'ID', array( 'user_login' => $login ) ) );
	}
} );

test( '管理员建号不传密码返回 422，带合法密码建号后可登录', function (): void {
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

	$rejected = accountRecoveryDispatch( $database, '/api/action/admin/insert-user', 'POST', 90, array(
		'user' => array( 'user_login' => 'admincreated' ),
	) );
	assertSame( 422, $rejected['status'] );
	assertSame( null, $medoo->get( 'users', 'ID', array( 'user_login' => 'admincreated' ) ) );

	$accepted = accountRecoveryDispatch( $database, '/api/action/admin/insert-user', 'POST', 90, array(
		'user' => array( 'user_login' => 'admincreated', 'password' => 'strongpass123' ),
	) );
	assertSame( 200, $accepted['status'] );
	assertTrue( is_string( Auth::login( 'admincreated', 'strongpass123' ) ) );
} );
