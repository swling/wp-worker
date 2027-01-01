<?php
declare( strict_types=1 );

use App\Auth\DeviceBinding;
use App\Auth\PasswordHash;
use App\Service\UserService;

/**
 * 用户写路径的事务边界：用内存库触发器在角色、会话代际、绑定同步阶段制造失败，
 * 验证回滚后不留空壳用户、半更新密码或两表漂移的绑定，且事务深度归零。
 */

test( '新建用户时角色写入失败回滚主表', function (): void {
	$medoo = accountRecoveryFixture()[1];
	$medoo->exec( "CREATE TRIGGER fail_role BEFORE INSERT ON wp_usermeta WHEN NEW.meta_key = 'wp_capabilities' BEGIN SELECT RAISE(ABORT, 'role failed'); END" );

	$service = new UserService();
	assertThrows(
		PDOException::class,
		static function () use ( $service ): void {
			$service->create( array( 'user_login' => 'newbie', 'password' => 'pass12345' ) );
		}
	);
	assertSame( null, $medoo->get( 'users', 'ID', array( 'user_login' => 'newbie' ) ), '角色失败后 users 不应留下新行' );
	assertFalse( $medoo->inTransaction() );
} );

test( '改密时会话代际写入失败回滚密码哈希', function (): void {
	$medoo   = accountRecoveryFixture()[1];
	$oldHash = (string) $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) );
	$medoo->exec( "CREATE TRIGGER fail_version BEFORE INSERT ON wp_usermeta WHEN NEW.meta_key = 'wkr_token_version' BEGIN SELECT RAISE(ABORT, 'version failed'); END" );

	$service = new UserService();
	assertThrows(
		PDOException::class,
		static function () use ( $service ): void {
			$service->update( 7, array( 'password' => 'brandnew456' ) );
		}
	);
	assertSame( $oldHash, $medoo->get( 'users', 'user_pass', array( 'ID' => 7 ) ), '代际失败后密码哈希应回滚' );
	assertFalse( $medoo->inTransaction() );
} );

test( '删除用户时主表删除失败回滚 meta 清理', function (): void {
	$medoo = accountRecoveryFixture()[1];
	$medoo->exec( "CREATE TRIGGER fail_user_delete BEFORE DELETE ON wp_users BEGIN SELECT RAISE(ABORT, 'delete failed'); END" );

	$service = new UserService();
	assertThrows(
		PDOException::class,
		static function () use ( $service ): void {
			$service->delete( 7 );
		}
	);
	assertSame( array( 'author' => true ), unserialize( (string) $medoo->get( 'usermeta', 'meta_value', array( 'user_id' => 7, 'meta_key' => 'wp_capabilities' ) ) ) );
	assertFalse( $medoo->inTransaction() );
} );

test( '管理员改邮箱时绑定同步失败回滚主表邮箱', function (): void {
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
	$medoo->exec( "CREATE TRIGGER fail_unbind BEFORE DELETE ON wp_wnd_auths BEGIN SELECT RAISE(ABORT, 'unbind failed'); END" );

	assertThrows(
		PDOException::class,
		static function () use ( $database ): void {
			accountRecoveryDispatch( $database, '/api/action/admin/update-user', 'POST', 90, array(
				'user' => array( 'ID' => 7, 'user_email' => 'admin.new@example.com' ),
			) );
		}
	);
	assertSame( 'alice@example.com', $medoo->get( 'users', 'user_email', array( 'ID' => 7 ) ), '绑定同步失败后主表邮箱应回滚' );
	assertSame( 7, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'email', 'identifier' => 'alice@example.com' ) ) );
	assertSame( null, $medoo->get( 'wnd_auths', 'ID', array( 'type' => 'email', 'identifier' => 'admin.new@example.com' ) ) );
	assertFalse( $medoo->inTransaction() );
} );

test( '手机换绑清理旧绑定失败回滚新绑定', function (): void {
	$medoo = accountRecoveryFixture()[1];
	seedDeviceCode( $medoo, 'phone', '13900139000', '654321' );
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
	$medoo->exec( "CREATE TRIGGER fail_old_delete BEFORE DELETE ON wp_wnd_auths WHEN OLD.identifier = '13800138000' BEGIN SELECT RAISE(ABORT, 'delete failed'); END" );

	assertThrows(
		PDOException::class,
		static function (): void {
			DeviceBinding::bind( 7, 'phone', '13900139000' );
		}
	);
	assertSame( 0, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'phone', 'identifier' => '13900139000' ) ), '删旧失败后新手机不应仍归属该用户' );
	assertSame( 7, (int) $medoo->get( 'wnd_auths', 'user_id', array( 'type' => 'phone', 'identifier' => '13800138000' ) ) );
	assertSame( '654321', $medoo->get( 'wnd_auths', 'credential', array( 'type' => 'phone', 'identifier' => '13900139000' ) ) );
	assertFalse( $medoo->inTransaction() );
} );
