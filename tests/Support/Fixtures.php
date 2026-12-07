<?php
declare( strict_types=1 );

use App\Cache\CacheBackendFactory;
use App\Cache\QueryCache;
use App\Cache\RedisConnection;
use App\Config;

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
		'redis' => array(
			'enabled'  => true,
			'host'     => '127.0.0.1',
			'port'     => 6379,
			'password' => '',
			'database' => 0,
			'prefix'   => 'wpapi:',
			'ttl'      => 300,
		),
	);
}

function cacheFixture( string $database = 'db_a', string $prefix = 'wp_' ): Config {
	return Config::fromArray( fixtureConfig( $database, $prefix ) );
}

function resetCacheState(): void {
	QueryCache::resetStats();
	RedisConnection::drop();
	Redis::reset();
}

function useConfig( Config $config ): void {
	CacheBackendFactory::configure( $config );
}

function callsCount( string $method ): int {
	return count( array_keys( Redis::$calls, $method, true ) );
}
