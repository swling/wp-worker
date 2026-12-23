<?php
declare( strict_types=1 );

use App\Config;
use App\DB\Database;
use App\DB\RequestRowCache;
use App\DB\Table\Wpdb;

/**
 * Option 全局函数：按 WP 命名与返回值约定薄封装 Options 表，
 * 覆盖读写、新增、删除与数组值的序列化往返。
 */

/**
 * 构造只含 wp_options 的内存库夹具。
 *
 * @return array{0: Config, 1: Database, 2: Wpdb}
 */
function optionFunctionsFixture(): array {
	RequestRowCache::reset();
	\App\Cache\ObjectCache::resetRuntime();

	$values = fixtureConfig();
	$values['app']['debug']     = true;
	$values['db']['type']       = 'sqlite';
	$values['db']['database']   = ':memory:';
	$values['cache']['enabled'] = false;

	$config   = Config::fromArray( $values );
	$database = new Database( $config );
	$medoo    = $database->connection();
	$wpdb     = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	$GLOBALS['wpdb'] = $wpdb;
	wp_cache_flush_runtime();

	$medoo->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );

	return array( $config, $database, $wpdb );
}

test( 'get_option：不存在返回默认值，存在时按写入类型还原值', static function (): void {
	$fixture = optionFunctionsFixture();

	assertFalse( get_option( 'missing' ) );
	assertSame( 'fallback', get_option( 'missing', 'fallback' ) );

	add_option( 'plain', 'hello' );
	assertSame( 'hello', get_option( 'plain' ) );

	add_option( 'payload', array( 'default_avatar_url' => 'https://example.com/a.jpg' ) );
	assertSame( array( 'default_avatar_url' => 'https://example.com/a.jpg' ), get_option( 'payload' ) );
} );

test( 'update_option：不存在时新增，存在时更新并写回 autoload', static function (): void {
	$fixture = optionFunctionsFixture();
	$medoo   = $fixture[2]->medoo();

	assertTrue( update_option( 'wnd', array( 'a' => 1 ) ) );
	assertSame( array( 'a' => 1 ), get_option( 'wnd' ) );

	assertTrue( update_option( 'wnd', array( 'a' => 2 ), 'off' ) );
	assertSame( array( 'a' => 2 ), get_option( 'wnd' ) );
	assertSame( 'off', $medoo->get( 'options', 'autoload', array( 'option_name' => 'wnd' ) ) );
} );

test( 'add_option：已存在不覆盖，空选项名返回 false', static function (): void {
	optionFunctionsFixture();

	assertTrue( add_option( 'site', 'first' ) );
	assertFalse( add_option( 'site', 'second' ) );
	assertSame( 'first', get_option( 'site' ) );
	assertFalse( add_option( '', 'ignored' ) );
} );

test( 'wkr_get_config：集中读取 wnd 配置，缺失或非数组时返回空数组', static function (): void {
	optionFunctionsFixture();

	assertSame( array(), wkr_get_config() );

	add_option( 'wnd', array( 'default_avatar_url' => 'https://example.com/a.jpg' ) );
	assertSame( array( 'default_avatar_url' => 'https://example.com/a.jpg' ), wkr_get_config() );

	update_option( 'wnd', 'not-an-array' );
	assertSame( array(), wkr_get_config() );
} );

test( 'wkr_update_config：写入配置，与 wkr_get_config 对称读写', static function (): void {
	optionFunctionsFixture();

	assertTrue( wkr_update_config( array( 'front_page' => 'home' ) ) );
	assertSame( array( 'front_page' => 'home' ), wkr_get_config() );

	$medoo = $GLOBALS['wpdb']->medoo();
	assertSame( 'yes', $medoo->get( 'options', 'autoload', array( 'option_name' => 'wnd' ) ) );
} );

test( 'delete_option：删除存在的选项，重复删除返回 false', static function (): void {
	optionFunctionsFixture();

	add_option( 'gone', 'value' );
	assertTrue( delete_option( 'gone' ) );
	assertFalse( get_option( 'gone' ) );
	assertFalse( delete_option( 'gone' ) );
} );
