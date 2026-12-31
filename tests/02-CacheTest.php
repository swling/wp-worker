<?php
declare( strict_types=1 );

use App\Cache\Backend\CacheBackend;
use App\Cache\Backend\CacheBackendException;
use App\Cache\Backend\CacheBackendFactory;
use App\Cache\GenerationKeys;
use App\Cache\ObjectCache;
use App\Cache\QueryCache;
use App\Cache\Backend\RedisConnection;
use App\Config;
use App\Http\HttpException;
use App\Http\RateLimiter;
use App\Http\Request;

/**
 * 测试用持久化后端：只存编码后的字符串，并记录每次访问。
 */
final class RecordingCacheBackend implements CacheBackend {
	/** @var array<string, string> */
	public array $values = array();

	/** @var array<int, string> */
	public array $calls = array();

	/** @var array<int, array<string, string>> 每次批量写的完整键 => 值 */
	public array $batchItems = array();

	/** @var array<string, int> 完整键名 => 写入时的过期秒数 */
	public array $expires = array();

	public bool $fail        = false;
	public bool $failSet     = false;
	public bool $failDelete  = false;
	public bool $rejectBatch = false;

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

		$this->values[ $name ]  = $payload;
		$this->expires[ $name ] = $expire;

		return true;
	}

	/**
	 * @param array<string, string> $items  完整缓存键 => 编码后的值。
	 * @param int                   $expire 过期秒数。
	 * @return bool 是否写入成功。
	 */
	#[\Override]
	public function setMultiple( array $items, int $expire ): bool {
		$this->calls[]     = 'setMultiple';
		$this->batchItems[] = $items;

		if ( $this->fail || $this->failSet ) {
			throw new CacheBackendException( '模拟后端写失败' );
		}

		if ( $this->rejectBatch ) {
			return false;
		}

		foreach ( $items as $name => $payload ) {
			$this->values[ $name ] = $payload;
		}

		return true;
	}

	/**
	 * @param string $name 完整缓存键。
	 * @return bool 是否删除了已存在的键。
	 */
	public function delete( string $name ): bool {
		$this->calls[] = 'delete';

		if ( $this->failDelete ) {
			throw new CacheBackendException( '模拟后端删除失败' );
		}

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
	return GenerationKeys::cache( 'wkr:', 'App\\Api\\Query\\Posts', $input, $generations );
}

test( '缓存键忽略参数与代际键的排列顺序', function (): void {
	$a = cacheKey( array( 'page' => 2, 'type' => 'post' ), array( 'b' => 2, 'a' => 1 ) );
	$b = cacheKey( array( 'type' => 'post', 'page' => 2 ), array( 'a' => 1, 'b' => 2 ) );

	assertSame( $a, $b );
	assertNotSame( $a, GenerationKeys::table( 'wkr:', 'posts' ) );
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
	assertSame( 'skipped', QueryCache::meta()['query_cache'] );
	assertSame( 1, $calls );
	assertSame( array(), Redis::$calls );

	$values               = fixtureConfig();
	$values['cache']['enabled'] = false;
	CacheBackendFactory::configure( Config::fromArray( $values ) );
	RedisConnection::drop();

	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', array(), 300, $loader );
	assertSame( 'off', QueryCache::meta()['query_cache'] );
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
		assertSame( 'miss', QueryCache::meta()['query_cache'] );
		$before = count( $backend->calls );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 0, $loader );
		assertSame( 'skipped', QueryCache::meta()['query_cache'] );
		assertSame( 2, $calls, 'TTL 为 0 时直接查库，不读旧缓存' );
		assertSame( $before, count( $backend->calls ), 'TTL 为 0 时不访问后端' );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, -1, $loader );
		assertSame( 'skipped', QueryCache::meta()['query_cache'] );
		assertSame( 3, $calls );

		// 全局 TTL 为 0 关闭整个持久层，与 ObjectCache::status 同为 off；接口级正值也不再回灌或读旧缓存。
		$values                 = fixtureConfig();
		$values['cache']['ttl'] = 0;
		CacheBackendFactory::configure( Config::fromArray( $values ) );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, null, $loader );
		assertSame( 'off', QueryCache::meta()['query_cache'] );
		assertSame( 4, $calls );
		assertSame( 'off', ObjectCache::meta()['status'], '全局 TTL 非正时两个缓存层口径一致' );
		$before = count( $backend->calls );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
		assertSame( 'off', QueryCache::meta()['query_cache'], '全局关闭优先于接口级 TTL' );
		assertSame( 5, $calls );
		assertSame( $before, count( $backend->calls ) );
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
	assertSame( 'miss', QueryCache::meta()['query_cache'] );
	assertSame( 1, $calls );

	$second = $cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
	assertSame( 'hit', QueryCache::meta()['query_cache'] );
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
	assertSame( 'hit', QueryCache::meta()['query_cache'], '无关表失效不应影响本接口' );
	assertSame( 1, $calls );

	RedisConnection::get()->incr( GenerationKeys::table( $config->cachePrefix, 'posts' ) );
	$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
	assertSame( 'miss', QueryCache::meta()['query_cache'] );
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
	assertSame( 'degraded', QueryCache::meta()['query_cache'] );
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
	assertSame( 'degraded', QueryCache::meta()['query_cache'] );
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
		assertSame( 'miss', QueryCache::meta()['query_cache'] );
		assertSame( array( 'getMultiple', 'get', 'set' ), $backend->calls );

		$cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', $input, 300, $loader );
		assertSame( 'hit', QueryCache::meta()['query_cache'] );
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
		assertSame( 'degraded', QueryCache::meta()['query_cache'] );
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

test( '对象缓存删除失败时本请求不再读回后端旧值', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		wp_cache_set( 'views', 10, 'stats', 60 );
		assertSame( 10, wp_cache_get( 'views', 'stats', false, $found ) );
		assertTrue( $found );

		$backend->failDelete = true;
		$backend->calls      = array();
		assertTrue( wp_cache_delete( 'views', 'stats' ), '请求内已有值时删除返回 true' );
		$backend->calls = array();

		assertSame( false, wp_cache_get( 'views', 'stats', false, $found ), '失效失败后不回灌后端旧值' );
		assertFalse( $found );
		assertSame( array(), $backend->calls, '后端异常后本请求不再访问后端' );

		wp_cache_set( 'views', 20, 'stats', 60 );
		assertSame( 20, wp_cache_get( 'views', 'stats', false, $found ), '写后读命中请求内新值' );
		assertTrue( $found );

		resetCacheState();
		$backend->failDelete = false;
		$backend->calls      = array();
		wp_cache_get( 'views', 'stats', false, $found );
		assertSame( array( 'get' ), $backend->calls, '新请求恢复后端访问' );
	} finally {
		CacheBackendFactory::setBackend( null );
		resetCacheState();
	}
} );

test( '对象缓存批量写异常时本请求降级为仅请求内缓存', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	$backend        = new RecordingCacheBackend();
	$backend->failSet = true;
	CacheBackendFactory::setBackend( $backend );

	try {
		assertSame( array( 'a' => true ), wp_cache_set_multiple( array( 'a' => 1 ), 'stats', 60 ) );
		assertSame( 1, wp_cache_get( 'a', 'stats', false, $found ) );
		assertTrue( $found );
		assertSame( array( 'setMultiple' ), $backend->calls, '后端异常后本请求不再访问后端' );
	} finally {
		CacheBackendFactory::setBackend( null );
		resetCacheState();
	}
} );

test( '对象缓存批量写部分失败时不回填未落盘的值', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	$backend          = new RecordingCacheBackend();
	$backend->rejectBatch = true;
	CacheBackendFactory::setBackend( $backend );

	try {
		assertSame(
			array( 'a' => false, 'b' => false ),
			wp_cache_set_multiple( array( 'a' => 1, 'b' => 2 ), 'stats', 60 )
		);
		assertSame( false, wp_cache_get( 'a', 'stats', false, $found ), '不把未落盘的值写进请求内缓存' );
		assertFalse( $found );
	} finally {
		CacheBackendFactory::setBackend( null );
		resetCacheState();
	}
} );

test( '对象缓存批量写经 Redis pipeline 一次提交', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	CacheBackendFactory::setBackend( null );
	ObjectCache::resetRuntime();

	assertSame( array( 'a' => true, 'b' => true ), wp_cache_set_multiple( array( 'a' => 1, 'b' => 2 ), 'stats', 60 ) );
	assertSame( 1, callsCount( 'pipeline' ) );
	assertSame( 1, callsCount( 'exec' ) );

	ObjectCache::resetRuntime();
	assertSame( array( 'a' => 1, 'b' => 2, 'c' => false ), wp_cache_get_multiple( array( 'a', 'b', 'c' ), 'stats' ) );
} );

test( '代际值异常时查询缓存跳过读写，与行级缓存故障口径一致', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$genKey = GenerationKeys::table( CacheBackendFactory::prefix(), 'posts' );
		$backend->values[ $genKey ] = 'invalid';
		$backend->values[ cacheKey( array(), array( $genKey => 0 ) ) ] = '{"items":[1]}';

		$cache  = new QueryCache();
		$loader = static fn (): array => array( 'items' => array( 2 ) );
		$result = $cache->getOrLoad( array( 'posts' ), 'App\\Api\\Query\\Posts', array(), 300, $loader );
		assertSame( array( 'items' => array( 2 ) ), $result, '代际异常直接查库，不读旧正文' );
		assertSame( 'degraded', QueryCache::meta()['query_cache'] );
		assertSame( array(), array_keys( $backend->calls, 'set', true ), '代际异常不回填缓存' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'wp_cache_* 默认过期时间取全局 cache.ttl，不写永不过期键', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$ttl    = CacheBackendFactory::defaultTtl();
		$minTtl = (int) ceil( $ttl * 0.9 );
		$maxTtl = (int) floor( $ttl * 1.1 );

		assertTrue( wp_cache_set( 'k', 'v', 'stats' ), '默认 expire=0 仍写入' );
		$singleExpire = $backend->expires[ CacheBackendFactory::prefix() . 'obj:stats:k' ] ?? 0;
		assertTrue(
			$singleExpire >= $minTtl && $singleExpire <= $maxTtl,
			'写入使用全局 TTL 加 ±10% 抖动，而非永不过期'
		);

		assertSame( array( 'a' => true, 'b' => true ), wp_cache_add_multiple( array( 'a' => 1, 'b' => 2 ), 'stats' ) );
		$batchExpire = $backend->expires[ CacheBackendFactory::prefix() . 'obj:stats:a' ] ?? 0;
		assertTrue(
			$batchExpire >= $minTtl && $batchExpire <= $maxTtl,
			'批量写同样使用带抖动的全局 TTL'
		);
	} finally {
		CacheBackendFactory::setBackend( null );
		ObjectCache::resetRuntime();
	}
} );

test( 'ObjectCache::getTtlWithJitter 对正数加 ±10% 抖动，非正数原样返回', static function (): void {
	assertSame( 0, ObjectCache::getTtlWithJitter( 0 ) );
	assertSame( -1, ObjectCache::getTtlWithJitter( -1 ) );

	for ( $i = 0; $i < 50; $i++ ) {
		$ttl = ObjectCache::getTtlWithJitter( 300 );
		assertTrue( $ttl >= 270 && $ttl <= 330, '抖动结果落在 300 秒的 ±10% 范围内' );
	}
} );

test( '持久层关闭时 wp_cache_incr/decr 增减请求内整数', function (): void {
	resetCacheState();
	$config                    = fixtureConfig( 'db_a' );
	$config['cache']['enabled'] = false;
	CacheBackendFactory::setBackend( null );
	useConfig( Config::fromArray( $config ) );
	ObjectCache::resetRuntime();

	try {
		assertFalse( wp_cache_incr( 'counter', 1, 'stats' ), '键不存在时返回 false' );
		assertTrue( wp_cache_set( 'counter', 5, 'stats' ) );
		assertSame( 8, wp_cache_incr( 'counter', 3, 'stats' ) );
		assertSame( 6, wp_cache_decr( 'counter', 2, 'stats' ) );
		assertSame( 6, wp_cache_get( 'counter', 'stats' ) );

		assertTrue( wp_cache_set( 'text', 'abc', 'stats' ) );
		assertFalse( wp_cache_incr( 'text', 1, 'stats' ), '非整数不增减' );
	} finally {
		ObjectCache::resetRuntime();
		useConfig( cacheFixture( 'db_a' ) );
	}
} );

test( 'cache.ttl 非正时 RateLimiter 与对象缓存一并放行', function (): void {
	resetCacheState();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	$server = $_SERVER;
	$_SERVER['REQUEST_URI'] = '/api/test-limit';
	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	$request = Request::fromGlobals();
	$_SERVER = $server;

	try {
		assertThrows( HttpException::class, static function () use ( $request ): void {
			RateLimiter::check( $request, 1, 60 );
			RateLimiter::check( $request, 1, 60 );
		}, '持久层启用时限流仍生效' );
		assertContains( 'change', $backend->calls );

		$values                 = fixtureConfig();
		$values['cache']['ttl'] = 0;
		useConfig( Config::fromArray( $values ) );
		$backend->calls = array();

		RateLimiter::check( $request, 1, 60 );
		RateLimiter::check( $request, 1, 60 );
		assertSame( array(), array_keys( $backend->calls, 'change', true ), '全局 ttl 非正时放行且不写后端' );
	} finally {
		CacheBackendFactory::setBackend( null );
		useConfig( cacheFixture( 'db_a' ) );
	}
} );
