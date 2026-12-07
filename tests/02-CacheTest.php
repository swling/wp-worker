<?php
declare( strict_types=1 );

use App\Cache\CacheBackend;
use App\Cache\CacheBackendException;
use App\Cache\CacheBackendFactory;
use App\Cache\GenerationKeys;
use App\Cache\ObjectCache;
use App\Cache\QueryCache;
use App\Cache\RedisConnection;
use App\Config;

/**
 * 测试用持久化后端：只存编码后的字符串，并记录每次访问。
 */
final class RecordingCacheBackend implements CacheBackend {
	/** @var array<string, string> */
	public array $values = array();

	/** @var array<int, string> */
	public array $calls = array();

	public bool $fail    = false;
	public bool $failSet = false;

	/**
	 * @param string $name 完整缓存键。
	 * @return string|false 原始值；未命中为 false。
	 */
	public function get( string $name ): string|false {
		$this->calls[] = 'get';

		if ( $this->fail ) {
			throw new CacheBackendException( '模拟后端读失败' );
		}

		return $this->values[ $name ] ?? false;
	}

	/**
	 * @param array<int, string> $names 完整缓存键列表。
	 * @return array<string, string|false> 完整缓存键 => 原始值或 false。
	 */
	public function getMultiple( array $names ): array {
		$this->calls[] = 'getMultiple';
		$result        = array();

		foreach ( $names as $name ) {
			$result[ $name ] = $this->values[ $name ] ?? false;
		}

		return $result;
	}

	/**
	 * @param string  $name      完整缓存键。
	 * @param string  $payload   编码后的值。
	 * @param int     $expire    过期秒数。
	 * @param ?string $condition 写入条件。
	 * @return bool 是否写入成功。
	 */
	public function set( string $name, string $payload, int $expire, ?string $condition ): bool {
		$this->calls[] = 'set';

		if ( $this->fail ) {
			throw new CacheBackendException( '模拟后端写失败' );
		}

		if ( $this->failSet ) {
			throw new CacheBackendException( '模拟后端写失败' );
		}

		if ( $condition === 'nx' && array_key_exists( $name, $this->values ) ) {
			return false;
		}

		if ( $condition === 'xx' && ! array_key_exists( $name, $this->values ) ) {
			return false;
		}

		$this->values[ $name ] = $payload;

		return true;
	}

	/**
	 * @param string $name 完整缓存键。
	 * @return bool 是否删除了已存在的键。
	 */
	public function delete( string $name ): bool {
		$this->calls[] = 'delete';
		$exists        = array_key_exists( $name, $this->values );

		unset( $this->values[ $name ] );

		return $exists;
	}

	/**
	 * @param string $name      完整缓存键。
	 * @param int    $offset    增减量。
	 * @param bool   $decrement 是否递减。
	 * @return int|false 变化后的值。
	 */
	public function change( string $name, int $offset, bool $decrement ): int|false {
		$this->calls[] = 'change';
		$value                 = (int) ( $this->values[ $name ] ?? 0 ) + ( $decrement ? -$offset : $offset );
		$this->values[ $name ] = (string) $value;

		return $value;
	}

	/**
	 * @param string $name 完整缓存键。
	 * @param int    $ttl  过期秒数。
	 * @return bool 是否设置成功。
	 */
	public function expire( string $name, int $ttl ): bool {
		$this->calls[] = 'expire';

		return array_key_exists( $name, $this->values );
	}

	/**
	 * @param string $prefix 键前缀。
	 * @return bool 是否完成删除。
	 */
	public function flushByPrefix( string $prefix ): bool {
		$this->calls[] = 'flushByPrefix:' . $prefix;

		if ( $this->fail ) {
			throw new CacheBackendException( '模拟后端清空失败' );
		}

		foreach ( array_keys( $this->values ) as $name ) {
			if ( str_starts_with( $name, $prefix ) ) {
				unset( $this->values[ $name ] );
			}
		}

		return true;
	}

	/**
	 * @return bool 是否可用。
	 */
	public function ping(): bool {
		$this->calls[] = 'ping';

		return ! $this->fail;
	}
}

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
	$values['cache']['enabled'] = false;
	CacheBackendFactory::configure( Config::fromArray( $values ) );
	RedisConnection::drop();

	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', array(), 300, $loader );
	assertSame( 'off', QueryCache::meta()['cache'] );
	assertSame( 2, $calls );
	assertSame( array(), Redis::$calls );
} );

test( 'TTL 非正数时完全绕过查询缓存', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$cache  = new QueryCache();
		$calls  = 0;
		$loader = static function () use ( &$calls ): array {
			++$calls;
			return array( 'items' => array( 1 ) );
		};
		$input  = array( 'page' => 1 );

		// 先写一条正常缓存，确认关闭后不会读到旧值。
		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
		assertSame( 'miss', QueryCache::meta()['cache'] );
		$before = count( $backend->calls );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 0, $loader );
		assertSame( 'skipped', QueryCache::meta()['cache'] );
		assertSame( 2, $calls, 'TTL 为 0 时直接查库，不读旧缓存' );
		assertSame( $before, count( $backend->calls ), 'TTL 为 0 时不访问后端' );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, -1, $loader );
		assertSame( 'skipped', QueryCache::meta()['cache'] );
		assertSame( 3, $calls );

		// 全局 TTL 为 0 同样关闭；接口显式指定正值仍能读到旧缓存。
		$values                 = fixtureConfig();
		$values['cache']['ttl'] = 0;
		CacheBackendFactory::configure( Config::fromArray( $values ) );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, null, $loader );
		assertSame( 'skipped', QueryCache::meta()['cache'] );
		assertSame( 4, $calls );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
		assertSame( 'hit', QueryCache::meta()['cache'], '接口级正值覆盖全局关闭值' );
		assertSame( 4, $calls );
	} finally {
		CacheBackendFactory::setBackend( null );
		useConfig( cacheFixture() );
	}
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

	RedisConnection::get()->incr( GenerationKeys::table( $config->cachePrefix, 'users' ) );
	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
	assertSame( 'hit', QueryCache::meta()['cache'], '无关表失效不应影响本接口' );
	assertSame( 1, $calls );

	RedisConnection::get()->incr( GenerationKeys::table( $config->cachePrefix, 'posts' ) );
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
	$values['cache']['enabled'] = false;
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

test( '对象缓存的持久化读写全部走注入的后端', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	ObjectCache::resetRuntime();
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		assertTrue( wp_cache_set( 'views', 7, 'stats', 60 ) );
		assertSame( array( 'set' ), $backend->calls );

		assertSame( 7, wp_cache_get( 'views', 'stats', false, $found ) );
		assertTrue( $found );
		assertSame( array( 'set' ), $backend->calls, '请求内命中不应再访问后端' );

		assertSame( 7, wp_cache_get( 'views', 'stats', true, $found ) );
		assertSame( array( 'set', 'get' ), $backend->calls );

		assertTrue( wp_cache_flush_runtime() );
		assertSame( array( 'views' => 7, 'other' => false ), wp_cache_get_multiple( array( 'views', 'other' ), 'stats' ) );
		assertSame( array( 'set', 'get', 'getMultiple' ), $backend->calls );

		assertSame( 8, wp_cache_incr( 'views', 1, 'stats' ) );
		assertSame( array( 'set', 'get', 'getMultiple', 'change' ), $backend->calls );

		assertTrue( wp_cache_delete( 'views', 'stats' ) );
		assertSame( false, wp_cache_get( 'views', 'stats', false, $found ) );
		assertFalse( $found );

		$prefix = cacheFixture()->cachePrefix . 'obj:stats:';
		assertTrue( wp_cache_flush_group( 'stats' ) );
		assertSame( 'flushByPrefix:' . $prefix, $backend->calls[ array_key_last( $backend->calls ) ] );
		assertTrue( wp_cache_flush() );
	} finally {
		CacheBackendFactory::setBackend( null );
		ObjectCache::resetRuntime();
	}
} );

test( '查询缓存也走注入的后端', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$cache  = new QueryCache();
		$calls  = 0;
		$loader = static function () use ( &$calls ): array {
			++$calls;
			return array( 'items' => array( 1 ) );
		};
		$input  = array( 'page' => 1 );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
		assertSame( 'miss', QueryCache::meta()['cache'] );
		assertSame( array( 'getMultiple', 'get', 'set' ), $backend->calls );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
		assertSame( 'hit', QueryCache::meta()['cache'] );
		assertSame( 1, $calls, '命中缓存不应再次执行查询' );
		assertSame( array( 'getMultiple', 'get', 'set', 'getMultiple', 'get' ), $backend->calls );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '查询缓存写入失败时不重复查库', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	$backend          = new RecordingCacheBackend();
	$backend->failSet = true;
	CacheBackendFactory::setBackend( $backend );

	try {
		$cache  = new QueryCache();
		$calls  = 0;
		$loader = static function () use ( &$calls ): array {
			++$calls;
			return array( 'items' => array( 1 ) );
		};

		$data = $cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', array(), 300, $loader );
		assertSame( array( 'items' => array( 1 ) ), $data );
		assertSame( 1, $calls, '写入失败不应重复查库' );
		assertSame( 'unavailable', QueryCache::meta()['cache'] );
		assertSame( array( 'getMultiple', 'get', 'set' ), $backend->calls );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '对象缓存后端失败时退化为请求内缓存', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	ObjectCache::resetRuntime();
	$backend        = new RecordingCacheBackend();
	$backend->fail  = true;
	CacheBackendFactory::setBackend( $backend );

	try {
		assertTrue( wp_cache_set( 'views', 42, 'stats', 0 ), '写入失败时仍写入请求内缓存' );
		assertSame( 42, wp_cache_get( 'views', 'stats', false, $found ) );
		assertTrue( $found );
		assertSame( array( 'set' ), $backend->calls );

		assertSame( false, wp_cache_get( 'other', 'stats', true, $found ), '绕过请求内缓存时读不到值' );
		assertFalse( $found );
		assertSame( false, wp_cache_flush() );
	} finally {
		CacheBackendFactory::setBackend( null );
		ObjectCache::resetRuntime();
	}
} );
