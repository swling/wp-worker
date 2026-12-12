<?php
declare( strict_types=1 );

use App\DB\LoggedMedoo;
use App\DB\Table\Users;
use App\DB\Table\Wpdb;

/**
 * Row 必填列校验：insert 前逐列检查 $required，缺列抛 InvalidArgumentException 且不写库。
 * 用内存库跑真实 Users 子类（required = user_login），锁住这条写入契约，
 * 防止校验扩展点被绕过或删除而无人察觉。
 */

/** 建一张独立的内存库 users 表并接管 $wpdb。 */
function requiredDb(): void {
	App\DB\RequestRowCache::reset();
	$medoo = new LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'prefix'   => 'wp_',
			'logging'  => false,
		)
	);
	$GLOBALS['wpdb'] = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY, user_login TEXT, user_email TEXT )' );
}

test( '缺少必填列时 insert 抛异常且未写库', function (): void {
	requiredDb();
	$users = new Users();

	assertThrows(
		InvalidArgumentException::class,
		static function () use ( $users ): void {
			$users->insert( array( 'user_email' => 'alice@example.com' ) );
		},
		'缺少 user_login 应抛 InvalidArgumentException'
	);
	assertSame( 0, $users->count(), '校验失败不应写入任何行' );
} );

test( '必填列齐全时 insert 正常写入并返回主键', function (): void {
	requiredDb();
	$users = new Users();

	$id = $users->insert( array( 'user_login' => 'alice', 'user_email' => 'alice@example.com' ) );

	assertTrue( $id > 0, '必填列齐全应写入成功并返回主键' );
	assertSame( 'alice', $users->get( $id )['user_login'] );
} );

test( '必填列存在但值为 null 时同样抛异常', function (): void {
	requiredDb();
	$users = new Users();

	assertThrows(
		InvalidArgumentException::class,
		static function () use ( $users ): void {
			$users->insert( array( 'user_login' => null ) );
		},
		'isset 判定下 null 值应视为缺失'
	);
} );

test( '多列必填缺任一列都抛异常', function (): void {
	requiredDb();

	// 用匿名子类声明两列必填，验证 assertRequired 逐列检查。
	$row = new class extends App\DB\Row {
		protected string $table      = 'users';
		protected string $object     = 'user';
		protected string $primaryKey = 'ID';
		/** @var array<int, string> */
		protected array $required = array( 'user_login', 'user_email' );
	};

	assertThrows(
		InvalidArgumentException::class,
		static function () use ( $row ): void {
			$row->insert( array( 'user_login' => 'bob' ) );
		},
		'缺第二列 user_email 应抛异常'
	);
	assertThrows(
		InvalidArgumentException::class,
		static function () use ( $row ): void {
			$row->insert( array( 'user_email' => 'bob@example.com' ) );
		},
		'缺第一列 user_login 应抛异常'
	);
	assertSame( 0, $row->count(), '两次失败写入都不应落库' );
} );
