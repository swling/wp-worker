<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Auth\PasswordHash;
use App\DB\Table\Users;
use App\Service\ServiceException;
use App\Service\UserService;

/**
 * 密码哈希与 trim 口径：预哈希防 bcrypt 72 字节截断、4096 字节上限、读写两端统一首尾空白，
 * 只接受本格式，不兼容旧哈希。
 */

test( '预哈希保留长密码尾部熵，前 72 字节相同不再互认', function (): void {
	$longA = str_repeat( 'a', 80 ) . 'TAIL-ONE';
	$longB = str_repeat( 'a', 80 ) . 'TAIL-TWO';

	$hashA = PasswordHash::hashPassword( $longA );
	$hashB = PasswordHash::hashPassword( $longB );

	assertTrue( str_starts_with( $hashA, '$wp$' ) );
	assertNotSame( $hashA, $hashB );
	assertTrue( PasswordHash::verifyPassword( $longA, $hashA ) );
	assertFalse( PasswordHash::verifyPassword( $longB, $hashA ) );
} );

test( '超过 4096 字节的密码拒绝写入与验密，策略校验返回 422', function (): void {
	$tooLong = str_repeat( 'a', 4097 );
	$valid   = PasswordHash::hashPassword( 'validpass123' );

	assertFalse( PasswordHash::verifyPassword( $tooLong, $valid ) );
	assertThrows( ServiceException::class, static function () use ( $tooLong ): void {
		PasswordHash::hashPassword( $tooLong );
	} );

	try {
		UserService::checkNewPassword( $tooLong, $tooLong );
		assertTrue( false, '超长密码应抛 422' );
	} catch ( ServiceException $e ) {
		assertSame( 422, $e->status );
		assertTrue( isset( $e->errors['password'] ) );
	}
} );

test( '首尾空白口径统一：策略、改密动作与登录一致', function (): void {
	$fixture  = accountRecoveryFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];

	UserService::checkNewPassword( '  trimmed456  ', 'trimmed456' );

	$response = accountRecoveryDispatch( $database, '/api/action/user/update-password', 'POST', 7, array(
		'user' => array(
			'current_password'      => '  oldpass123  ',
			'password'              => '  trimmed456  ',
			'password_confirmation' => 'trimmed456',
		),
	) );
	assertSame( 200, $response['status'] );

	$hash = (string) $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) );
	assertTrue( str_starts_with( $hash, '$wp$' ) );
	assertTrue( PasswordHash::verifyPassword( 'trimmed456', $hash ) );
	assertTrue( PasswordHash::verifyPassword( '  trimmed456  ', $hash ) );
	assertFalse( PasswordHash::verifyPassword( 'oldpass123', $hash ) );
	assertTrue( is_string( Auth::login( 'alice', 'trimmed456' ) ) );
} );

test( '建号传带首尾空白的密码后按原密码登录成功', function (): void {
	accountRecoveryFixture();
	$userId = ( new UserService() )->create( array(
		'user_login' => 'spaceduser',
		'password'   => '  spacedpass123  ',
	) );
	$hash = (string) ( new Users() )->get( $userId )['user_pass'];

	assertTrue( PasswordHash::verifyPassword( 'spacedpass123', $hash ) );
	assertTrue( is_string( Auth::login( 'spaceduser', 'spacedpass123' ) ) );
} );

test( '不兼容旧哈希格式：普通 bcrypt 哈希直接验密失败', function (): void {
	$fixture = accountRecoveryFixture();
	$legacy  = password_hash( 'oldpass123', PASSWORD_BCRYPT );
	( new Users() )->update( array( 'user_pass' => $legacy ), array( 'ID' => 7 ) );

	assertFalse( PasswordHash::verifyPassword( 'oldpass123', $legacy ) );
	assertFalse( is_string( Auth::login( 'alice', 'oldpass123' ) ) );
} );
