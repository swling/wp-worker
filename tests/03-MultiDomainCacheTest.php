<?php
declare( strict_types=1 );

use App\Cache\GenerationKeys;
use App\Cache\QueryCache;
use App\Cache\Backend\RedisConnection;
use App\Config;

test( '域名指向不同 Redis 时各持一条连接，切回时复用', function (): void {
	skipIfNoFakeRedis();
	resetCacheState();

	$a        = cacheFixture( 'db_a' );
	$b        = cacheFixture( 'db_b' );
	$override = static function ( array $params, Config $config ): array {
		if ( $config->dbName === 'db_b' ) {
			$params['port'] = 6380;
		}

		return $params;
	};

	add_filter( 'wkr_redis_connection_params', $override, 10, 2 );

	try {
		RedisConnection::configure( $a );
		RedisConnection::drop();
		$connectionA = RedisConnection::get();

		RedisConnection::configure( $b );
		RedisConnection::drop();
		$connectionB = RedisConnection::get();

		assertNotSame( $connectionA, $connectionB, '不同 Redis 参数应各持一条连接' );
		assertSame( 2, callsCount( 'connect' ) );

		RedisConnection::configure( $a );
		assertSame( $connectionA, RedisConnection::get(), '切回原域名应复用旧连接' );
		assertSame( 2, callsCount( 'connect' ) );
	} finally {
		remove_filter( 'wkr_redis_connection_params', $override, 10 );
		RedisConnection::configure( $a );
	}
} );

test( '共享 Redis 时不同域名的缓存正文互不串读', function (): void {
	skipIfNoFakeRedis();
	resetCacheState();
	useConfig( cacheFixture( 'db_a' ) );

	$cache  = new QueryCache();
	$input  = array( 'page' => 1 );
	$loadA  = static fn (): array => array( 'site' => 'a' );
	$loadB  = static fn (): array => array( 'site' => 'b' );

	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loadA );
	assertSame( 'miss', QueryCache::meta()['query_cache'] );

	useConfig( cacheFixture( 'db_b' ) );
	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loadB );
	assertSame( 'miss', QueryCache::meta()['query_cache'], '不同域名的缓存前缀不同，不应命中对方正文' );

	useConfig( cacheFixture( 'db_a' ) );
	$result = $cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loadA );
	assertSame( 'hit', QueryCache::meta()['query_cache'], '切回原域名应命中自己的缓存' );
	assertSame( 'a', $result['site'] );
	assertSame( 2, count( Redis::$store ) );
	assertSame( 1, callsCount( 'connect' ), '共用同一 Redis 时跨域名不重建连接' );
} );

test( '一个域名失效不影响另一个域名', function (): void {
	skipIfNoFakeRedis();
	resetCacheState();

	$configA = cacheFixture( 'db_a' );
	$configB = cacheFixture( 'db_b' );
	useConfig( $configA );

	$cache = new QueryCache();
	$input = array( 'page' => 1 );
	$loadA = static fn (): array => array( 'site' => 'a', 'n' => 1 );
	$loadB = static fn (): array => array( 'site' => 'b', 'n' => 1 );

	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loadA );
	useConfig( $configB );
	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loadB );

	RedisConnection::get()->incr( GenerationKeys::table( $configA->cachePrefix, 'posts' ) );

	useConfig( $configB );
	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loadB );
	assertSame( 'hit', QueryCache::meta()['query_cache'], 'A 域名失效不应影响 B 域名' );

	useConfig( $configA );
	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loadA );
	assertSame( 'miss', QueryCache::meta()['query_cache'] );
} );
