<?php
declare( strict_types=1 );

use App\Cache\GenerationKeys;
use App\Cache\ObjectCache;
use App\Cache\QueryCache;
use App\Cache\RedisConnection;
use App\Config;

/**
 * @param array<string, mixed> $input
 * @param array<string, int> $generations
 */
function cacheKey( array $input, array $generations ): string {
	return GenerationKeys::cache( 'wpapi:', 'App\\Api\\Query\\Posts', $input, $generations );
}

test( '缓存键忽略参数与代际键的排列顺序', function (): void {
	$a = cacheKey( array( 'page' => 2, 'type' => 'post' ), array( 'b' => 2, 'a' => 1 ) );
	$b = cacheKey( array( 'type' => 'post', 'page' => 2 ), array( 'a' => 1, 'b' => 2 ) );

	assertSame( $a, $b );
	assertNotSame( $a, GenerationKeys::table( 'wpapi:', 'posts' ) );
	assertNotSame( $a, cacheKey( array( 'page' => 3, 'type' => 'post' ), array( 'b' => 2, 'a' => 1 ) ) );
} );

test( '未声明依赖表与未启用 Redis 时不走缓存', function (): void {
	skipIfNoFakeRedis();
	resetCacheState();
	useConfig( cacheFixture() );

	$cache = new QueryCache();
	$calls = 0;
	$loader = static function () use ( &$calls ): array {
		++$calls;
		return array( 'items' => array( 1 ) );
	};

	$cache->getOrLoad( array(), 'App\\Api\\Query\\Posts', array(), 300, $loader );
	assertSame( 'skipped', QueryCache::meta()['cache'] );
	assertSame( 1, $calls );
	assertSame( array(), Redis::$calls );

	$values               = fixtureConfig();
	$values['redis']['enabled'] = false;
	RedisConnection::configure( Config::fromArray( $values ) );
	RedisConnection::drop();

	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', array(), 300, $loader );
	assertSame( 'off', QueryCache::meta()['cache'] );
	assertSame( 2, $calls );
	assertSame( array(), Redis::$calls );
} );

test( '首次查询回填，第二次命中，不重复查库', function (): void {
	skipIfNoFakeRedis();
	resetCacheState();
	$config = cacheFixture();
	useConfig( $config );

	$cache  = new QueryCache();
	$calls  = 0;
	$loader = static function () use ( &$calls ): array {
		++$calls;
		return array( 'items' => array( 1, 2 ) );
	};

	$input = array( 'page' => 1 );
	$first = $cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
	assertSame( 'miss', QueryCache::meta()['cache'] );
	assertSame( 1, $calls );

	$second = $cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
	assertSame( 'hit', QueryCache::meta()['cache'] );
	assertSame( 1, $calls, '命中缓存不应再次执行查询' );
	assertSame( $first, $second );
} );

test( '只有依赖表的代际递增会让缓存失效', function (): void {
	skipIfNoFakeRedis();
	resetCacheState();
	$config = cacheFixture();
	useConfig( $config );

	$cache  = new QueryCache();
	$calls  = 0;
	$loader = static function () use ( &$calls ): array {
		++$calls;
		return array( 'items' => array( $calls ) );
	};

	$input = array( 'page' => 1 );
	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );

	RedisConnection::get()->incr( GenerationKeys::table( $config->redisPrefix, 'users' ) );
	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
	assertSame( 'hit', QueryCache::meta()['cache'], '无关表失效不应影响本接口' );
	assertSame( 1, $calls );

	RedisConnection::get()->incr( GenerationKeys::table( $config->redisPrefix, 'posts' ) );
	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
	assertSame( 'miss', QueryCache::meta()['cache'] );
	assertSame( 2, $calls, '代际变化后应重新查库' );
} );

test( 'Redis 读写失败时绕过缓存并丢弃共享连接', function (): void {
	skipIfNoFakeRedis();
	resetCacheState();
	useConfig( cacheFixture() );
	Redis::failWhen( 'mGet' );

	$cache  = new QueryCache();
	$calls  = 0;
	$loader = static function () use ( &$calls ): array {
		++$calls;
		return array( 'items' => array( 1 ) );
	};

	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', array(), 300, $loader );
	assertSame( 'unavailable', QueryCache::meta()['cache'] );
	assertSame( 1, $calls );
	assertSame( 1, callsCount( 'connect' ) );

	RedisConnection::get();
	assertSame( 2, callsCount( 'connect' ), '失败的连接应被丢弃，下次重新建立' );
} );

test( 'Redis 建连失败时直接查库', function (): void {
	skipIfNoFakeRedis();
	resetCacheState();
	useConfig( cacheFixture() );
	Redis::$connectFail = true;

	$cache  = new QueryCache();
	$calls  = 0;
	$loader = static function () use ( &$calls ): array {
		++$calls;
		return array( 'items' => array( 1 ) );
	};

	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', array(), 300, $loader );
	assertSame( 'unavailable', QueryCache::meta()['cache'] );
	assertSame( 1, $calls );
} );

test( '对象缓存：未启用 Redis 时同请求内复用，flush_runtime 只清请求内缓存', function (): void {
	$values                     = fixtureConfig();
	$values['redis']['enabled'] = false;
	useConfig( Config::fromArray( $values ) );
	RedisConnection::drop();
	ObjectCache::resetRuntime();

	assertSame( false, wp_cache_get( 'views', 'stats', false, $found ) );
	assertFalse( $found );
	assertTrue( wp_cache_set( 'views', 12, 'stats', 0 ) );
	assertSame( 12, wp_cache_get( 'views', 'stats', false, $found ) );
	assertTrue( $found );

	assertTrue( wp_cache_flush_runtime() );
	assertSame( false, wp_cache_get( 'views', 'stats', false, $found ) );
	assertFalse( $found );

	useConfig( cacheFixture() );
	RedisConnection::drop();
} );
