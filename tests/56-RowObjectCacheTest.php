<?php
declare( strict_types=1 );

use App\Cache\Backend\CacheBackend;
use App\Cache\Backend\CacheBackendException;
use App\Cache\Backend\CacheBackendFactory;
use App\Cache\GenerationKeys;
use App\Cache\Invalidator;
use App\Cache\ObjectCache;
use App\Cache\RowObjectCache;
use App\Config;
use App\DB\LoggedMedoo;
use App\DB\Row;
use App\DB\Table\Wpdb;

/**
 * 启用行级精确持久缓存的测试表：主键、单字段身份与复合身份。
 */
final class RowObjectCachePosts extends Row {
	protected string $table = 'posts';
	protected string $object = 'post';
	protected string $primaryKey = 'ID';
	protected array $uniqueKeys = array( 'post_title', array( 'post_type', 'post_title' ) );
	protected bool $persistentRowCache = true;
}

/**
 * 关闭行级精确缓存的测试表。
 */
final class RowObjectCacheNoPrimePosts extends Row {
	protected string $table = 'posts';
	protected string $object = 'post';
	protected string $primaryKey = 'ID';
	protected bool $persistentRowCache = false;
}

/**
 * 精确持久缓存的内存后端探针：记录读写与删除键，可模拟故障。
 */
final class RowObjectCacheProbe implements CacheBackend {
	/** @var array<string, string> */
	public array $values = array();

	/** @var array<int, string> */
	public array $deletes = array();

	/** @var array<int, string> */
	public array $flushes = array();

	public bool $fail = false;

	public bool $failFlush = false;

	#[\Override]
	public function get( string $name ): string|false {
		if ( $this->fail ) {
			throw new CacheBackendException( '模拟后端读失败' );
		}

		return $this->values[ $name ] ?? false;
	}

	/**
	 * @param array<int, string> $names
	 * @return array<string, string|false>
	 */
	#[\Override]
	public function getMultiple( array $names ): array {
		$result = array();
		foreach ( $names as $name ) {
			$result[ $name ] = $this->get( $name );
		}

		return $result;
	}

	#[\Override]
	public function set( string $name, string $payload, int $expire, ?string $condition ): bool {
		if ( $this->fail ) {
			throw new CacheBackendException( '模拟后端写失败' );
		}

		$this->values[ $name ] = $payload;
		return true;
	}

	#[\Override]
	public function setMultiple( array $items, int $expire ): bool {
		if ( $this->fail ) {
			throw new CacheBackendException( '模拟后端写失败' );
		}

		foreach ( $items as $name => $payload ) {
			$this->values[ $name ] = $payload;
		}

		return true;
	}

	#[\Override]
	public function delete( string $name ): bool {
		$this->deletes[] = $name;
		unset( $this->values[ $name ] );
		return true;
	}

	#[\Override]
	public function change( string $name, int $offset, bool $decrement ): int|false {
		$value                 = (int) ( $this->values[ $name ] ?? 0 ) + ( $decrement ? -$offset : $offset );
		$this->values[ $name ] = (string) $value;
		return $value;
	}

	#[\Override]
	public function expire( string $name, int $ttl ): bool {
		return true;
	}

	#[\Override]
	public function flushByPrefix( string $prefix ): bool {
		$this->flushes[] = $prefix;

		if ( $this->failFlush ) {
			throw new CacheBackendException( '模拟后端清空失败' );
		}
		foreach ( array_keys( $this->values ) as $name ) {
			if ( str_starts_with( $name, $prefix ) ) {
				unset( $this->values[ $name ] );
			}
		}

		return true;
	}

	#[\Override]
	public function ping(): bool {
		return ! $this->fail;
	}

	/**
	 * 只取精确行缓存条目，排除表代际键。
	 * @return array<string, string> 完整键名 => 原始值
	 */
	public function rowValues(): array {
		$result = array();
		foreach ( $this->values as $name => $payload ) {
			if ( str_contains( $name, 'obj:row%3A' ) ) {
				$result[ $name ] = $payload;
			}
		}

		return $result;
	}
}

/**
 * 建一张带 SQL 日志的独立内存库。
 * @return LoggedMedoo
 */
function rowObjectCacheDb(): LoggedMedoo {
	ObjectCache::resetRuntime();
	$medoo = new LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'prefix'   => 'wp_',
			'logging'  => true,
		)
	);
	$GLOBALS['wpdb'] = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	$medoo->exec( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_title TEXT DEFAULT "", post_type TEXT DEFAULT "post", comment_count INTEGER DEFAULT 0 )' );

	return $medoo;
}

/**
 * 模拟新请求：清空请求级缓存，保留后端注入。
 * @return void 无返回值
 */
function resetRowObjectCacheRequest(): void {
	ObjectCache::resetRuntime();
}

/**
 * 还原测试注入，避免污染后续用例。
 * @return void 无返回值
 */
function resetRowObjectCacheState(): void {
	ObjectCache::resetRuntime();
	CacheBackendFactory::setBackend( null );
	useConfig( cacheFixture( 'db_a' ) );
}

test( '按主键或唯一键查询跨请求命中行级持久缓存，其他条件不写精确层', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		$queries = $medoo->queryCount();

		assertSame( 'hello', $posts->get( $id )['post_title'] );
		assertSame( $queries + 1, $medoo->queryCount(), '首次读查库一次' );
		assertSame( 1, count( $probe->rowValues() ), '主键等值读只写一条精确条目' );

		// 非身份条件读不写精确层。
		$posts->find( array( 'comment_count' => 0 ) );
		assertSame( 1, count( $probe->rowValues() ), '非身份读不写精确层' );

		// 跨请求按主键读，直接命中精确层。
		resetRowObjectCacheRequest();
		$queries = $medoo->queryCount();
		assertSame( 'hello', ( new RowObjectCachePosts() )->get( $id )['post_title'] );
		assertSame( $queries, $medoo->queryCount(), '跨请求命中精确层不查库' );

		// 复合身份字段顺序不影响键名。
		resetRowObjectCacheRequest();
		$queries = $medoo->queryCount();
		assertSame( 'hello', ( new RowObjectCachePosts() )->find( array( 'post_title' => 'hello', 'post_type' => 'post' ) )['post_title'] );
		assertSame( $queries + 1, $medoo->queryCount(), '首次按复合身份读查库一次' );

		resetRowObjectCacheRequest();
		$queries = $medoo->queryCount();
		assertSame( 'hello', ( new RowObjectCachePosts() )->find( array( 'post_type' => 'post', 'post_title' => 'hello' ) )['post_title'] );
		assertSame( $queries, $medoo->queryCount(), '字段顺序不影响复合身份命中' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '单行更新按旧行精确删除所有身份键，写后立即可见', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		$posts->get( $id );
		$posts->getBy( 'post_title', 'hello' );
		$posts->find( array( 'post_type' => 'post', 'post_title' => 'hello' ) );
		assertSame( 3, count( $probe->rowValues() ), '主键、单字段与复合身份各写一条' );

		$probe->deletes = array();
		$posts->update( array( 'comment_count' => 7 ), array( 'ID' => $id ) );
		assertSame( 3, count( $probe->deletes ), '按旧行算出并删除全部三条身份键' );
		assertSame( array(), $probe->rowValues(), '写后精确条目已清空' );

		resetRowObjectCacheRequest();
		assertSame( 7, ( new RowObjectCachePosts() )->get( $id )['comment_count'], '跨请求读到更新后的值' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '唯一身份列被改写时旧键与新键都清理，不留脏缓存', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		$posts->getBy( 'post_title', 'hello' );
		$posts->update( array( 'post_title' => 'world' ), array( 'ID' => $id ) );

		resetRowObjectCacheRequest();
		assertSame( null, ( new RowObjectCachePosts() )->getBy( 'post_title', 'hello' ), '旧唯一值不再命中' );
		assertSame( 'world', ( new RowObjectCachePosts() )->getBy( 'post_title', 'world' )['post_title'], '新唯一值读到新行' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '删除单行后精确持久缓存失效', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		$posts->get( $id );
		$posts->delete( array( 'ID' => $id ) );

		resetRowObjectCacheRequest();
		assertSame( null, ( new RowObjectCachePosts() )->get( $id ), '删除后跨请求读到 null' );
		assertSame( null, ( new RowObjectCachePosts() )->getBy( 'post_title', 'hello' ), '删除后唯一身份缓存也失效' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '批量写无法定位旧行时整组清空精确缓存兜底', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id1   = $posts->insert( array( 'post_title' => 'one', 'post_type' => 'post' ) );
		$id2   = $posts->insert( array( 'post_title' => 'two', 'post_type' => 'post' ) );
		$posts->get( $id1 );
		$posts->get( $id2 );
		assertSame( 2, count( $probe->rowValues() ) );

		$probe->flushes = array();
		$posts->update( array( 'comment_count' => 9 ), array( 'post_type' => 'post' ) );
		assertSame( array(), $probe->rowValues(), '批量写清空精确条目' );
		assertNotSame( array(), $probe->flushes, '通过整组清空兜底' );

		resetRowObjectCacheRequest();
		assertSame( 9, ( new RowObjectCachePosts() )->get( $id1 )['comment_count'] );
		assertSame( 9, ( new RowObjectCachePosts() )->get( $id2 )['comment_count'] );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '原子加减后精确缓存失效，同请求读写一致', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		$posts->get( $id );
		$posts->incMultiple( array( 'ID' => $id ), array( 'comment_count' => 3 ) );

		resetRowObjectCacheRequest();
		assertSame( 3, ( new RowObjectCachePosts() )->get( $id )['comment_count'] );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '写库仍递增表代际供 QueryCache 失效', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		$posts->get( $id );
		assertSame( 1, count( $probe->rowValues() ) );
		$prefix = CacheBackendFactory::prefix();
		assertTrue( isset( $probe->values[ GenerationKeys::table( $prefix, 'posts' ) ] ), '写库仍递增表代际供 QueryCache 失效' );

		// 同请求写后立即可见：行级缓存按身份精确失效。
		$posts->update( array( 'post_title' => 'changed' ), array( 'ID' => $id ) );
		assertSame( 'changed', $posts->get( $id )['post_title'] );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '指定列读复用全列精确缓存并只裁输出；后端不可用时降级为请求内缓存', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		assertSame( array( 'post_title' => 'hello' ), $posts->find( array( 'ID' => $id ), array( 'post_title' ) ) );
		assertSame( 1, count( $probe->rowValues() ), '列白名单读写整行精确缓存' );

		$medoo->resetLog();
		assertSame( array( 'post_type' => 'post' ), $posts->find( array( 'ID' => $id ), array( 'post_type' ) ) );
		assertSame( 0, $medoo->queryCount(), '不同列白名单命中同一份全列缓存' );

		$probe->fail = true;
		assertSame( 'hello', $posts->get( $id )['post_title'] );
		assertSame( 'hello', ( new RowObjectCachePosts() )->get( $id )['post_title'], '后端异常时请求内层仍生效' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '非法 UTF-8 身份值按未命中处理，读写均不抛异常', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();
	$bad   = "\xB1\x31";

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => $bad, 'post_type' => 'post' ) );

		assertSame( $bad, $posts->find( array( 'post_title' => $bad ) )['post_title'], '非法身份值读走库不抛异常' );
		assertSame( array(), $probe->rowValues(), '非法身份值不写精确层' );

		// 主键合法、旧行含非法 UTF-8 身份值：按旧行算键时跳过非法组合，不抛异常。
		$posts->get( $id );
		assertSame( 1, count( $probe->rowValues() ) );
		$posts->update( array( 'comment_count' => 4 ), array( 'ID' => $id ) );
		assertSame( array(), $probe->rowValues(), '主键精确键仍被删除' );

		$probe->flushes = array();
		$posts->update( array( 'comment_count' => 5 ), array( 'post_title' => $bad ) );
		assertNotSame( array(), $probe->flushes, '非法身份写条件退回整组清空' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '缓存 ttl 非正时不写精确持久层', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	$config                 = fixtureConfig( 'db_a' );
	$config['cache']['ttl'] = 0;
	useConfig( Config::fromArray( $config ) );
	rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		$posts->get( $id );
		assertSame( array(), $probe->rowValues(), 'ttl=0 不写永不过期的行缓存条目' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '写前读旧行复用行级缓存，同请求读后写不额外查库', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts   = new RowObjectCachePosts();
		$id      = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		$posts->get( $id );
		$queries = $medoo->queryCount();
		$posts->update( array( 'comment_count' => 7 ), array( 'ID' => $id ) );
		assertSame( $queries + 1, $medoo->queryCount(), '写前旧行命中行级缓存，只执行 UPDATE' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '批量删除无法定位旧行时整组清空精确缓存', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id1   = $posts->insert( array( 'post_title' => 'one', 'post_type' => 'post' ) );
		$id2   = $posts->insert( array( 'post_title' => 'two', 'post_type' => 'post' ) );
		$posts->get( $id1 );
		$posts->get( $id2 );
		assertSame( 2, count( $probe->rowValues() ) );

		$posts->delete( array( 'post_type' => 'post' ) );
		assertSame( array(), $probe->rowValues(), '批量删除清空精确条目' );
		assertNotSame( array(), $probe->flushes, '通过整组清空兜底' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '批量写整组清空失败时不抛异常，后端旧条目留待 TTL', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'one', 'post_type' => 'post' ) );
		$posts->get( $id );

		$probe->failFlush = true;
		assertSame( 1, $posts->update( array( 'comment_count' => 9 ), array( 'post_type' => 'post' ) ), '写库不受清空失败影响' );
		assertNotSame( array(), $probe->flushes, '仍尝试整组清空' );
		assertSame( 1, count( $probe->rowValues() ), '后端清空失败时旧条目留待 TTL，属于精确删除的已知限制' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '未配置持久化后端时由 ObjectCache 用请求内缓存兜底，写后精确失效', function (): void {
	$config                    = fixtureConfig( 'db_a' );
	$config['cache']['enabled'] = false;
	CacheBackendFactory::setBackend( null );
	useConfig( Config::fromArray( $config ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		$queries = $medoo->queryCount();

		assertSame( 'hello', $posts->get( $id )['post_title'] );
		assertSame( $queries + 1, $medoo->queryCount(), '首次读查库一次' );

		assertSame( 'hello', $posts->get( $id )['post_title'] );
		assertSame( $queries + 1, $medoo->queryCount(), '重复读命中请求内兜底，不再查库' );

		$posts->update( array( 'post_title' => 'changed' ), array( 'ID' => $id ) );
		assertSame( 'changed', $posts->get( $id )['post_title'], '写后按身份精确失效，读到新值' );

		resetRowObjectCacheRequest();
		$queries = $medoo->queryCount();
		assertSame( 'changed', $posts->get( $id )['post_title'] );
		assertSame( $queries + 1, $medoo->queryCount(), '请求结束清空兜底缓存后重新查库' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '行级缓存键保留标量类型，避免 false 与空串碰撞', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	rowObjectCacheDb();

	try {
		$cache = new RowObjectCache(
			'posts',
			array(
				'primary_key' => 'ID',
				'unique_keys' => array( 'flag' ),
			)
		);
		$cache->setRow( array( 'flag' => false ), array( 'ID' => 1, 'flag' => false ) );
		$cache->setRow( array( 'flag' => '' ), array( 'ID' => 2, 'flag' => '' ) );

		assertSame( array( 'ID' => 1, 'flag' => false ), $cache->getRow( array( 'flag' => false ) ) );
		assertSame( array( 'ID' => 2, 'flag' => '' ), $cache->getRow( array( 'flag' => '' ) ) );
		assertSame( 2, count( $probe->rowValues() ), '布尔 false 与空串各自缓存，键不碰撞' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '外部失效清掉行级精确缓存，Row 内部写只递增代际不扫描整组', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'hello', 'post_type' => 'post' ) );
		$posts->get( $id );
		assertSame( 1, count( $probe->rowValues() ), '行级缓存已写入' );

		$probe->flushes = array();
		$posts->update( array( 'comment_count' => 3 ), array( 'ID' => $id ) );
		assertSame( array(), $probe->flushes, 'Row 内部写只做精确删除，不扫描行级组' );

		$posts->get( $id );
		assertSame( 1, count( $probe->rowValues() ), '写后重新缓存新行' );

		$probe->flushes = array();
		Invalidator::invalidate( 'posts' );
		assertSame( 1, count( $probe->flushes ), '外部失效按行级组扫描一次' );
		assertSame( CacheBackendFactory::prefix() . 'obj:row%3Aposts:', $probe->flushes[0] ?? '', '清空的是 row:posts 组' );
		assertSame( array(), $probe->rowValues(), '后端行级条目已清空' );

		resetRowObjectCacheRequest();
		$queries = $medoo->queryCount();
		assertSame( 'hello', ( new RowObjectCachePosts() )->get( $id )['post_title'] );
		assertSame( $queries + 1, $medoo->queryCount(), '外部失效后跨请求重新查库' );

		$posts->get( $id );
		$probe->flushes = array();
		Invalidator::incrementTableGeneration( 'posts' );
		assertSame( array(), $probe->flushes, '仅递增代际不扫描行级组' );
		assertSame( 1, count( $probe->rowValues() ), '行级条目保留' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '批量预填先读已缓存行，只查未命中的 ID', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts  = new RowObjectCachePosts();
		$first  = $posts->insert( array( 'post_title' => 'one', 'post_type' => 'post' ) );
		$second = $posts->insert( array( 'post_title' => 'two', 'post_type' => 'post' ) );
		$posts->get( $first );
		assertSame( 1, count( $probe->rowValues() ), '只缓存第一行' );

		resetRowObjectCacheRequest();
		$medoo->resetLog();
		$posts->primeRowsByIds( 'ID', array( $first, $second ) );
		$queries = $medoo->loggedQueries();
		assertSame( 1, count( $queries ), '只发一条 IN 查询' );
		assertFalse( str_contains( $queries[0]['sql'], (string) $first ), '已缓存的 ID 不再查库' );
		assertTrue( str_contains( $queries[0]['sql'], (string) $second ), '未命中的 ID 才查库' );
		assertSame( 4, count( $probe->rowValues() ), '已缓存行保留主键键，新行写入主键与唯一键共三条' );

		resetRowObjectCacheRequest();
		$medoo->resetLog();
		assertSame( 'one', ( new RowObjectCachePosts() )->get( $first )['post_title'] );
		assertSame( 'two', ( new RowObjectCachePosts() )->get( $second )['post_title'] );
		assertSame( 0, $medoo->queryCount(), '跨请求按主键读两行都命中精确缓存' );

		$medoo->resetLog();
		$posts->primeRowsByIds( 'ID', array( $first, $second ) );
		assertSame( 0, $medoo->queryCount(), '全部命中时不再查库' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '关闭行级缓存的表批量预填不发查询', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCacheNoPrimePosts();
		$id    = $posts->insert( array( 'post_title' => 'one', 'post_type' => 'post' ) );
		$medoo->resetLog();
		$posts->primeRowsByIds( 'ID', array( $id ) );
		assertSame( 0, $medoo->queryCount(), '行级缓存关闭时预填直接跳过' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( '多行结果缓存按值排序条件，IN 列表顺序不同命中同一键', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	$medoo = rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$posts->insert( array( 'post_title' => 'one', 'post_type' => 'post' ) );
		$posts->insert( array( 'post_title' => 'two', 'post_type' => 'page' ) );
		$medoo->resetLog();

		$first = $posts->select( array( 'post_type' => array( 'post', 'page' ) ) );
		assertSame( 1, count( $medoo->loggedQueries() ), '首次查询回源一次' );
		assertSame( 2, count( $first ) );

		$medoo->resetLog();
		$second = $posts->select( array( 'post_type' => array( 'page', 'post' ) ) );
		assertSame( 0, $medoo->queryCount(), 'IN 值顺序不同命中同一多行结果缓存' );
		assertSame( $first, $second );

		$medoo->resetLog();
		assertSame( 1, count( $posts->select( array( 'post_type' => 'post' ) ) ) );
		assertSame( 1, count( $medoo->loggedQueries() ), '等值条件不复用 IN 缓存' );
		$medoo->resetLog();
		assertSame( 1, count( $posts->select( array( 'post_type' => 'page' ) ) ) );
		assertSame( 1, count( $medoo->loggedQueries() ), '关联数组只排键不排值，不同字段值分开缓存' );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( 'meta.object_cache 统计 Row 与 Rows 对象缓存的命中与分组明细', function (): void {
	$probe = new RowObjectCacheProbe();
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );
	rowObjectCacheDb();

	try {
		$posts = new RowObjectCachePosts();
		$id    = $posts->insert( array( 'post_title' => 'one', 'post_type' => 'post' ) );

		$posts->get( $id );
		$posts->get( $id );
		ObjectCache::setMultiple( array( 7 => array( 'k' => 'v' ) ), 'wkr_post_meta', 300 );
		ObjectCache::getMultiple( array( 7 ), 'wkr_post_meta' );
		ObjectCache::getMultiple( array( 8 ), 'wkr_post_meta' );

		$meta = ObjectCache::meta( true );
		assertSame( 'active', $meta['status'] );
		assertSame( 2, $meta['runtime'] );
		assertSame( 0, $meta['backend'] );
		assertSame( 2, $meta['miss'] );
		assertSame( 2, $meta['write'] );
		assertSame( array( 'runtime' => 1, 'backend' => 0, 'miss' => 1, 'write' => 1 ), $meta['groups']['row:posts'] );
		assertSame( array( 'runtime' => 1, 'backend' => 0, 'miss' => 1, 'write' => 1 ), $meta['groups']['wkr_post_meta'] );
		assertSame( array( 'status' => 'active', 'runtime' => 2, 'backend' => 0, 'miss' => 2, 'write' => 2 ), ObjectCache::meta() );

		// 新请求统计清零后，重新累计的命中来自持久化后端。
		resetRowObjectCacheRequest();
		$posts->get( $id );
		ObjectCache::getMultiple( array( 7 ), 'wkr_post_meta' );

		$meta = ObjectCache::meta( true );
		assertSame( 0, $meta['runtime'] );
		assertSame( 2, $meta['backend'] );
		assertSame( 0, $meta['miss'] );
		assertSame( 1, $meta['groups']['row:posts']['backend'] );
		assertSame( 1, $meta['groups']['wkr_post_meta']['backend'] );
	} finally {
		resetRowObjectCacheState();
	}
} );

test( 'ObjectCache::meta() 区分持久层关闭与后端异常降级', function (): void {
	$probe = new RowObjectCacheProbe();
	$probe->fail = true;
	CacheBackendFactory::setBackend( $probe );
	useConfig( cacheFixture( 'db_a' ) );

	try {
		$found = false;
		ObjectCache::get( 1, 'probe', $found );
		assertSame( 'degraded', ObjectCache::meta()['status'] );
	} finally {
		resetRowObjectCacheState();
	}

	$config                    = fixtureConfig();
	$config['cache']['enabled'] = false;
	useConfig( Config::fromArray( $config ) );

	try {
		$found = false;
		ObjectCache::get( 1, 'probe', $found );
		assertSame( 'off', ObjectCache::meta()['status'] );
	} finally {
		resetRowObjectCacheState();
	}
} );
