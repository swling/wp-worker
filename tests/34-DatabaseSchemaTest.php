<?php
declare( strict_types=1 );

use App\DB\LoggedMedoo;
use App\DB\Table\Wpdb;
use App\Schema\DatabaseSchema;

/**
 * 数据表结构声明测试：核对 19 张表的清单、占位符替换与已存在检测。
 * SQLite 不支持 MySQL 原样 DDL，这里只验证声明与拼装，不执行建表。
 */

/** @return Wpdb 内存库上的 $wpdb 兼容实例 */
function databaseSchemaFixture(): Wpdb {
	return new Wpdb(
		new LoggedMedoo(
			array(
				'type'     => 'sqlite',
				'database' => ':memory:',
				'prefix'   => 'wp_',
			)
		),
		'wp_',
		'utf8mb4'
	);
}

test( '表清单为原生 12 张加插件 7 张，共 19 张', static function (): void {
	$properties = DatabaseSchema::getProperties();

	assertSame( 19, count( $properties ) );
	assertSame(
		array(
			'posts', 'postmeta', 'comments', 'commentmeta', 'links', 'options',
			'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'users', 'usermeta',
			'wnd_auths', 'wnd_terms', 'wnd_users', 'wnd_transactions', 'wnd_mails', 'wnd_analyses', 'wnd_attachments',
		),
		$properties
	);
	assertSame( 12, count( array_filter( $properties, static fn ( string $p ): bool => ! str_starts_with( $p, 'wnd_' ) ) ) );
	assertSame( 7, count( array_filter( $properties, static fn ( string $p ): bool => str_starts_with( $p, 'wnd_' ) ) ) );
} );

test( '建表语句替换表名与字符集，占位符不残留', static function (): void {
	$wpdb       = databaseSchemaFixture();
	$statements = DatabaseSchema::getStatements( $wpdb );

	assertSame( DatabaseSchema::getProperties(), array_keys( $statements ) );

	foreach ( $statements as $property => $sql ) {
		assertTrue( str_starts_with( $sql, 'CREATE TABLE' ), $property . ' 不是建表语句' );
		assertTrue( str_contains( $sql, 'wp_' . $property ), $property . ' 未替换表名' );
		assertFalse( str_contains( $sql, '{table}' ), $property . ' 残留表名占位符' );
		assertFalse( str_contains( $sql, '{charset}' ), $property . ' 残留字符集占位符' );
		assertTrue( str_contains( $sql, 'utf8mb4_unicode_ci' ), $property . ' 未替换字符集' );
	}
} );

test( '原生表原样保留关键字段与索引', static function (): void {
	$statements = DatabaseSchema::getStatements( databaseSchemaFixture() );

	assertTrue( str_contains( $statements['posts'], 'KEY type_status_date (post_type,post_status,post_date,ID)' ) );
	assertTrue( str_contains( $statements['users'], 'user_pass varchar(255)' ) );
	assertTrue( str_contains( $statements['term_taxonomy'], 'UNIQUE KEY term_id_taxonomy (term_id,taxonomy)' ) );
	assertTrue( str_contains( $statements['comments'], 'KEY comment_approved_date_gmt (comment_approved,comment_date_gmt)' ) );
	assertFalse( str_contains( $statements['posts'], 'IF NOT EXISTS' ), '原生表不应带 IF NOT EXISTS' );
} );

test( '插件表原样保留字段与固定外键', static function (): void {
	$statements = DatabaseSchema::getStatements( databaseSchemaFixture() );

	assertTrue( str_starts_with( $statements['wnd_auths'], 'CREATE TABLE IF NOT EXISTS' ) );
	assertTrue( str_contains( $statements['wnd_transactions'], 'props json NOT NULL' ) );
	assertTrue( str_contains( $statements['wnd_mails'], "ENUM('unread', 'read', 'deleted')" ) );
	assertTrue( str_contains( $statements['wnd_analyses'], 'FOREIGN KEY (`post_id`) REFERENCES `wp_posts`(`ID`)' ) );
	assertTrue( str_contains( $statements['wnd_attachments'], 'status TINYINT(1) DEFAULT 1' ) );
} );

test( '自定义表注册到 $wpdb，原生表映射不被覆盖', static function (): void {
	$wpdb = databaseSchemaFixture();

	DatabaseSchema::register( $wpdb );

	assertSame( 'wp_posts', $wpdb->posts );
	assertSame( 'wp_termmeta', $wpdb->termmeta );
	assertSame( 'wp_wnd_auths', $wpdb->wnd_auths );
	assertSame( 'wp_wnd_attachments', $wpdb->wnd_attachments );
} );

test( '已存在检测比对完整表名且保持声明顺序', static function (): void {
	$wpdb = databaseSchemaFixture();

	assertSame(
		array( 'posts', 'options' ),
		DatabaseSchema::findExisting( $wpdb, array( 'wp_options', 'other_table', 'wp_posts' ) )
	);
	assertSame( array(), DatabaseSchema::findExisting( $wpdb, array( 'posts', 'options', 'unrelated' ) ) );
} );

test( '安装入口走浏览器：有数据中断、只建缺失表', static function (): void {
	$source = (string) file_get_contents( dirname( __DIR__ ) . '/install.php' );

	assertFalse( str_contains( $source, 'PHP_SAPI' ), '安装不应限制 CLI' );
	assertTrue( str_contains( $source, 'Content-Type: text/html' ), '浏览器入口应声明响应类型' );
	assertTrue( str_contains( $source, 'SHOW TABLES' ), '应先检查已存在的表' );
	// 判据是「前缀表是否有行数据」，有数据即中止，而非「表是否存在」。
	assertTrue( str_contains( $source, 'Installer::tablesHaveData' ), '有数据应中断' );
	assertFalse( str_contains( $source, 'Installer::configExists' ), '不应再用 config.php 拦截安装' );
	assertTrue( str_contains( $source, '$wpdb->query( $sql )' ), '应经 $wpdb 逐条建表' );
	// 只建缺失表：已存在的表跳过（不 DROP/改写）。
	assertTrue( str_contains( $source, 'in_array( $property, $existing' ), '应跳过已存在表、只建缺失' );
	assertTrue( str_contains( $source, 'DatabaseSchema::getStatements' ), '应使用统一声明' );
} );
