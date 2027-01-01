<?php
declare( strict_types=1 );

use App\Cache\Backend\CacheBackendFactory;
use App\Cache\ObjectCache;
use App\Cache\QueryCache;
use App\Cache\Backend\RedisConnection;
use App\Config;
use App\DB\LoggedMedoo;

/**
 * 测试夹具：不读项目里的 config.php，避免测试受本地真实配置影响。
 */

/**
 * @return array<string, mixed>
 */
function fixtureConfig( string $database = 'db_a', string $prefix = 'wp_' ): array {
	return array(
		'db'    => array(
			'type'     => 'mysql',
			'host'     => '127.0.0.1',
			'port'     => 3306,
			'database' => $database,
			'username' => 'test_user',
			'password' => 'test_password',
			'charset'  => 'utf8mb4',
			'prefix'   => $prefix,
		),
		'app'   => array(),
		'cache' => array(
			'enabled' => true,
			'prefix'  => 'wkr:',
			'ttl'     => 300,
		),
	);
}

function cacheFixture( string $database = 'db_a', string $prefix = 'wp_' ): Config {
	return Config::fromArray( fixtureConfig( $database, $prefix ) );
}

function resetCacheState(): void {
	QueryCache::resetStats();
	ObjectCache::resetRuntime();
	RedisConnection::drop();
	Redis::reset();
}

function useConfig( Config $config ): void {
	CacheBackendFactory::configure( $config );
}

function callsCount( string $method ): int {
	return count( array_keys( Redis::$calls, $method, true ) );
}

/** 建文章删除关联清理涉及的附件、统计、评论与评论 meta 表。 */
function createPostRelatedTables( LoggedMedoo $medoo ): void {
	$medoo->exec( 'CREATE TABLE IF NOT EXISTS wp_wnd_attachments (
		ID INTEGER PRIMARY KEY,
		post_id INTEGER DEFAULT 0,
		user_id INTEGER DEFAULT 0,
		attachment_id INTEGER DEFAULT 0,
		file_path TEXT DEFAULT "",
		mime_type TEXT DEFAULT "",
		meta_key TEXT DEFAULT "",
		created_at INTEGER DEFAULT 0,
		status INTEGER DEFAULT 1
	)' );
	$medoo->exec( 'CREATE TABLE IF NOT EXISTS wp_wnd_analyses (
		ID INTEGER PRIMARY KEY,
		post_id INTEGER DEFAULT 0,
		today_views INTEGER DEFAULT 0,
		week_views INTEGER DEFAULT 0,
		month_views INTEGER DEFAULT 0,
		total_views INTEGER DEFAULT 0,
		favorites_count INTEGER DEFAULT 0,
		rating_score REAL DEFAULT 0,
		rating_count INTEGER DEFAULT 0,
		last_viewed_date TEXT DEFAULT "1970-01-01"
	)' );
	$medoo->exec( 'CREATE TABLE IF NOT EXISTS wp_comments (
		comment_ID INTEGER PRIMARY KEY,
		comment_post_ID INTEGER DEFAULT 0,
		comment_content TEXT DEFAULT "",
		comment_approved TEXT DEFAULT "1"
	)' );
	$medoo->exec( 'CREATE TABLE IF NOT EXISTS wp_commentmeta (
		meta_id INTEGER PRIMARY KEY,
		comment_id INTEGER DEFAULT 0,
		meta_key TEXT,
		meta_value TEXT
	)' );
}
