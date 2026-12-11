<?php
declare( strict_types=1 );

/**
 * 从零安装：按 DatabaseSchema 的声明创建全部数据表。
 *
 * 通过浏览器访问 install.php 触发，仅用于新建项目，不做结构迁移；
 * 任何一张表已存在即中断，既避免覆盖已有数据，也防止重复执行。
 */

require_once __DIR__ . '/bootstrap.php';

use App\Config;
use App\DB\Database;
use App\Schema\DatabaseSchema;

header( 'Content-Type: text/plain; charset=utf-8' );

try {
	$config   = Config::fromFile();
	$database = new Database( $config );
	$wpdb     = $database->wpdb();

	// 旧代码通过全局 $wpdb 读取表名，安装时同样挂上，保证建表前后行为一致。
	$GLOBALS['wpdb'] = $wpdb;

	$statements = DatabaseSchema::statements( $wpdb );

	// 建表前先整体检查，任何一张已存在就中断，不执行任何 DDL。
	$present  = (array) $wpdb->get_col( 'SHOW TABLES' );
	$existing = DatabaseSchema::findExisting( $wpdb, $present );

	if ( $existing !== array() ) {
		http_response_code( 409 );
		echo 'Install aborted, tables already exist: ', implode( ', ', $existing ), PHP_EOL;
		return;
	}

	foreach ( $statements as $property => $sql ) {
		if ( $wpdb->query( $sql ) === false ) {
			http_response_code( 500 );
			echo 'Install failed on table ', $property, ': ', $wpdb->last_error, PHP_EOL;
			return;
		}
	}

	echo 'Installed ', count( $statements ), ' tables.', PHP_EOL;
} catch ( Throwable $e ) {
	http_response_code( 500 );
	echo 'Install failed: ', $e->getMessage(), PHP_EOL;
}
