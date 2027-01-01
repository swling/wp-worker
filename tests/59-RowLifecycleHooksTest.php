<?php
declare( strict_types=1 );

use App\DB\LoggedMedoo;
use App\DB\Table\Posts;
use App\DB\Table\Users;
use App\DB\Table\Wpdb;

/**
 * Row 写钩子的旧行/新行载荷与状态迁移通知。
 * 用内存库跑真实 Posts / Users 子类，验证统一钩子在单行写、批量写与原子加减下的契约。
 */

/** 建一张独立的内存库并接管 $wpdb。 */
function lifecycleDb(): void {
	resetCacheState();
	$medoo = new LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'prefix'   => 'wp_',
			'logging'  => false,
		)
	);
	$GLOBALS['wpdb'] = new Wpdb( $medoo, 'wp_', 'utf8mb4' );

	$medoo->exec( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_title TEXT DEFAULT "", post_type TEXT DEFAULT "post", post_name TEXT DEFAULT "", post_status TEXT DEFAULT "pending", comment_count INTEGER DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY, user_login TEXT, user_status INTEGER DEFAULT 0 )' );
}

test( '声明状态列后，insert 与状态变更 update 触发状态迁移，未变更不触发', function (): void {
	lifecycleDb();
	$calls = array();
	$cb    = static function ( int $id, mixed $oldStatus, mixed $newStatus, mixed $oldRow, mixed $newRow ) use ( &$calls ): void {
		$calls[] = array( $id, $oldStatus, $newStatus, $oldRow, $newRow );
	};

	add_action( 'wkr_post_status_changed', $cb, 10, 5 );
	try {
		$posts = new Posts();
		$id    = $posts->insert( array( 'post_title' => 'a', 'post_status' => 'pending' ) );
		assertSame( 1, count( $calls ), 'insert 应触发一次状态迁移' );
		assertSame( $id, $calls[0][0] );
		assertSame( null, $calls[0][1], 'insert 的旧态为 null' );
		assertSame( 'pending', $calls[0][2] );
		assertSame( null, $calls[0][3], 'insert 的旧行为 null' );
		assertSame( 'pending', $calls[0][4]['post_status'] );

		$posts->update( array( 'post_title' => 'b' ), array( 'ID' => $id ) );
		assertSame( 1, count( $calls ), '状态未变时不应触发迁移' );

		$posts->update( array( 'post_status' => 'publish' ), array( 'ID' => $id ) );
		assertSame( 2, count( $calls ), '状态变化应触发迁移' );
		assertSame( 'pending', $calls[1][1] );
		assertSame( 'publish', $calls[1][2] );
		assertSame( 'pending', $calls[1][3]['post_status'], '迁移回调应拿到写前整行' );
		assertSame( 'publish', $calls[1][4]['post_status'], '迁移回调应拿到合并后的写后整行' );
	} finally {
		remove_action( 'wkr_post_status_changed', $cb, 10 );
	}
} );

test( '未声明状态列的表不触发状态迁移', function (): void {
	lifecycleDb();
	$calls = array();
	$cb    = static function () use ( &$calls ): void {
		$calls[] = true;
	};

	add_action( 'wkr_user_status_changed', $cb );
	try {
		// Users 已声明 user_status 为状态列，这里显式清空以覆盖声明，验证未声明时的行为。
		$users = new Users( array( 'statusColumn' => '' ) );
		$id    = $users->insert( array( 'user_login' => 'alice' ) );
		$users->update( array( 'user_status' => 1 ), array( 'ID' => $id ) );

		assertSame( array(), $calls, '未声明状态列不应触发迁移钩子' );
	} finally {
		remove_action( 'wkr_user_status_changed', $cb );
	}
} );

test( 'update 的 before / after 钩子拿到写前与写后整行', function (): void {
	lifecycleDb();
	$before = array();
	$after  = array();
	$beforeCb = static function ( mixed $data, mixed $where, mixed $oldRow ) use ( &$before ): void {
		$before[] = $oldRow;
	};
	$afterCb = static function ( mixed $where, mixed $data, mixed $affected, mixed $oldRow, mixed $newRow ) use ( &$after ): void {
		$after[] = array( $oldRow, $newRow );
	};

	add_action( 'wkr_before_post_update', $beforeCb, 10, 3 );
	add_action( 'wkr_after_post_updated', $afterCb, 10, 5 );
	try {
		$posts = new Posts();
		$id    = $posts->insert( array( 'post_title' => 'a', 'post_status' => 'pending' ) );
		$posts->update( array( 'post_status' => 'publish' ), array( 'ID' => $id ) );

		assertSame( 1, count( $before ), 'before 应触发一次（insert 不触发 update 钩子）' );
		assertSame( 'pending', $before[0]['post_status'], 'before 应读到写前状态' );
		assertSame( 1, count( $after ) );
		assertSame( 'pending', $after[0][0]['post_status'] );
		assertSame( 'publish', $after[0][1]['post_status'] );
	} finally {
		remove_action( 'wkr_before_post_update', $beforeCb, 10 );
		remove_action( 'wkr_after_post_updated', $afterCb, 10 );
	}
} );

test( 'delete 单行带旧行，非身份条件批量删旧行为 null，原子加减新行为 null', function (): void {
	lifecycleDb();
	$deleted  = array();
	$updated  = array();
	$deleteCb = static function ( mixed $where, mixed $affected, mixed $oldRow ) use ( &$deleted ): void {
		$deleted[] = $oldRow;
	};
	$updateCb = static function ( mixed $where, mixed $data, mixed $affected, mixed $oldRow, mixed $newRow ) use ( &$updated ): void {
		$updated[] = array( $oldRow, $newRow );
	};

	add_action( 'wkr_after_post_deleted', $deleteCb, 10, 3 );
	add_action( 'wkr_after_post_updated', $updateCb, 10, 5 );
	try {
		$posts = new Posts();
		$id    = $posts->insert( array( 'post_title' => 'a', 'post_status' => 'pending' ) );
		$posts->incMultiple( array( 'ID' => $id ), array( 'comment_count' => 1 ) );
		assertSame( 1, count( $updated ) );
		assertSame( 0, $updated[0][0]['comment_count'], '原子加减应带写前旧行' );
		assertSame( null, $updated[0][1], '原子加减无法合并写后整行' );

		$posts->delete( array( 'post_type' => 'missing' ) );
		assertSame( array(), $deleted, '未命中不应触发删除通知' );
		$posts->delete( array( 'ID' => $id ) );
		assertSame( 1, count( $deleted ) );
		assertSame( 'a', $deleted[0]['post_title'], '主键删除应带写前旧行' );

		$posts->insert( array( 'post_title' => 'b', 'post_status' => 'pending' ) );
		$posts->delete( array( 'post_type' => 'post' ) );
		assertSame( 2, count( $deleted ), '批量删除只触发一次' );
		assertSame( null, $deleted[1], '非身份条件无法定位单行，旧行为 null' );
	} finally {
		remove_action( 'wkr_after_post_deleted', $deleteCb, 10 );
		remove_action( 'wkr_after_post_updated', $updateCb, 10 );
	}
} );
