<?php
declare( strict_types=1 );

use App\Auth\DeviceBinding;
use App\Auth\PasswordHash;
use App\DB\Database;
use App\DB\LoggedMedoo;
use App\DB\Table\WndUsers;

/**
 * 删除用户关联清理：users / usermeta / wnd_users / wnd_auths 同事务清理，
 * 余额未结清拒绝删除，任一清理失败整体回滚。
 */

/**
 * 在 accountRecoveryFixture 基础上补一名管理员，用于分发管理员删除动作。
 *
 * @return array{Database, LoggedMedoo}
 */
function deleteUserFixture(): array {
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

	return array( $database, $medoo );
}

test( '管理员删号后用户、统计与全部设备绑定一并清理，设备不再被占用', function (): void {
	$fixture  = deleteUserFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];

	foreach ( array(
		array( 'email', 'alice@example.com' ),
		array( 'phone', '13800138000' ),
		array( 'openid', 'wx-alice-001' ),
	) as $auth ) {
		$medoo->insert(
			'wnd_auths',
			array(
				'user_id'    => 7,
				'identifier' => $auth[1],
				'type'       => $auth[0],
				'credential' => '',
				'time'       => time(),
			)
		);
	}

	$response = accountRecoveryDispatch( $database, '/api/action/admin/delete-user', 'POST', 90, array(
		'user' => array( 'ID' => 7 ),
	) );

	assertSame( 200, $response['status'] );
	assertSame( null, $medoo->get( 'users', 'ID', array( 'ID' => 7 ) ) );
	assertSame( null, $medoo->get( 'usermeta', 'umeta_id', array( 'user_id' => 7 ) ) );
	assertSame( null, $medoo->get( 'wnd_users', 'ID', array( 'user_id' => 7 ) ) );
	assertSame( array(), $medoo->select( 'wnd_auths', 'ID', array( 'user_id' => 7 ) ) );
	assertSame( null, DeviceBinding::findUserByDevice( 'phone', '13800138000' ) );

	// 同一设备可立即归属新账号，证明 (type, identifier) 唯一键上的残留绑定已清干净。
	$medoo->insert(
		'wnd_auths',
		array(
			'user_id'    => 90,
			'identifier' => '13800138000',
			'type'       => 'phone',
			'credential' => '',
			'time'       => time(),
		)
	);
	assertSame( 90, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'phone', 'identifier' => '13800138000' ) ) );
	assertFalse( $medoo->inTransaction() );
} );

test( '账户余额未结清时拒绝删除，用户与关联表保持原样', function (): void {
	$fixture  = deleteUserFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];

	$medoo->insert(
		'wnd_auths',
		array(
			'user_id'    => 7,
			'identifier' => '13800138000',
			'type'       => 'phone',
			'credential' => '',
			'time'       => time(),
		)
	);
	$medoo->update( 'wnd_users', array( 'balance' => '12.50' ), array( 'user_id' => 7 ) );

	$response = accountRecoveryDispatch( $database, '/api/action/admin/delete-user', 'POST', 90, array(
		'user' => array( 'ID' => 7 ),
	) );

	assertSame( 400, $response['status'] );
	assertSame( 'balance_not_zero', $response['error']['code'] );
	assertSame( 7, (int) $medoo->get( 'users', 'ID', array( 'ID' => 7 ) ) );
	assertSame( 12.5, (float) $medoo->get( 'wnd_users', 'balance', array( 'user_id' => 7 ) ) );
	assertSame( array( 'author' => true ), unserialize( (string) $medoo->get( 'usermeta', 'meta_value', array( 'user_id' => 7, 'meta_key' => 'wp_capabilities' ) ) ) );
	assertSame( 7, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'phone', 'identifier' => '13800138000' ) ) );
	assertFalse( $medoo->inTransaction() );

	// 结清余额后可正常删除，并为后续审计留下原有交易流水；写库经 Row 以同步精确行缓存与代际。
	( new WndUsers() )->update( array( 'balance' => '0' ), array( 'user_id' => 7 ) );
	$response = accountRecoveryDispatch( $database, '/api/action/admin/delete-user', 'POST', 90, array(
		'user' => array( 'ID' => 7 ),
	) );
	assertSame( 200, $response['status'] );
	assertSame( null, $medoo->get( 'users', 'ID', array( 'ID' => 7 ) ) );
	assertSame( array(), $medoo->select( 'wnd_auths', 'ID', array( 'user_id' => 7 ) ) );
} );

test( '设备绑定清理失败回滚用户主表、统计与 meta', function (): void {
	$fixture  = deleteUserFixture();
	$database = $fixture[0];
	$medoo    = $fixture[1];

	$medoo->insert(
		'wnd_auths',
		array(
			'user_id'    => 7,
			'identifier' => '13800138000',
			'type'       => 'phone',
			'credential' => '',
			'time'       => time(),
		)
	);
	$medoo->exec( "CREATE TRIGGER fail_auths_delete BEFORE DELETE ON wp_wnd_auths BEGIN SELECT RAISE(ABORT, 'auths delete failed'); END" );

	assertThrows(
		PDOException::class,
		static function () use ( $database ): void {
			accountRecoveryDispatch( $database, '/api/action/admin/delete-user', 'POST', 90, array(
				'user' => array( 'ID' => 7 ),
			) );
		}
	);
	assertSame( 7, (int) $medoo->get( 'users', 'ID', array( 'ID' => 7 ) ) );
	assertSame( 1, (int) $medoo->count( 'wnd_users', array( 'user_id' => 7 ) ) );
	assertSame( array( 'author' => true ), unserialize( (string) $medoo->get( 'usermeta', 'meta_value', array( 'user_id' => 7, 'meta_key' => 'wp_capabilities' ) ) ) );
	assertSame( 7, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'phone', 'identifier' => '13800138000' ) ) );
	assertFalse( $medoo->inTransaction() );
} );
