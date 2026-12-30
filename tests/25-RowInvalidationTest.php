<?php
declare( strict_types=1 );

use App\Cache\Backend\CacheBackend;
use App\Cache\Backend\CacheBackendFactory;
use App\Cache\GenerationKeys;
use App\DB\LoggedMedoo;
use App\DB\Table\Posts;
use App\DB\Table\Terms;
use App\DB\Table\Users;
use App\DB\Table\Wpdb;

/**
 * Row 基类的写后失效。
 *
 * 验证四个写方法（新增 / 更新 / 原子加减 / 删除）在真正改动数据后，
 * 递增「当前请求域名配置」下对应表的代际键；未改动数据时不递增。
 * 用内存库跑写入、用探针后端记录被递增的键，均不依赖真实 Redis。
 */
final class InvalidationProbe implements CacheBackend {
	/** @var array<int, string> 记录每次 change 传入的完整键名 */
	public array $changes = array();

	public function get( string $name ): string|false {
		return false;
	}

	/**
	 * @param array<int, string> $names
	 * @return array<string, string|false>
	 */
	public function getMultiple( array $names ): array {
		return array();
	}

	public function set( string $name, string $payload, int $expire, ?string $condition ): bool {
		return true;
	}

	#[\Override]
	public function setMultiple( array $items, int $expire ): bool {
		return true;
	}

	public function delete( string $name ): bool {
		return true;
	}

	public function change( string $name, int $offset, bool $decrement ): int|false {
		$this->changes[] = $name;

		return $offset;
	}

	public function expire( string $name, int $ttl ): bool {
		return true;
	}

	public function flushByPrefix( string $prefix ): bool {
		return true;
	}

	public function ping(): bool {
		return true;
	}
}

/**
 * 建立一张独立的内存库并接管 $wpdb，含 posts / terms / users 三张表。
 * @return void 无返回值，设置全局 $wpdb
 */
function invalDb(): void {
	resetCacheState();
	$medoo = new LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'prefix'   => 'wp_',
			'logging'  => false,
		)
	);
	$GLOBALS['wpdb'] = new Wpdb( $medoo, 'wp_', 'utf8mb4' );

	$medoo->exec( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_title TEXT DEFAULT "", post_type TEXT DEFAULT "post", comment_count INTEGER DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_terms ( term_id INTEGER PRIMARY KEY, name TEXT, slug TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY, user_login TEXT, user_email TEXT )' );
}

test( '新增成功后递增 posts 表代际键', function (): void {
	$probe = new InvalidationProbe();
	CacheBackendFactory::setBackend( $probe );
	$config = cacheFixture( 'db_a' );
	useConfig( $config );
	invalDb();

	try {
		( new Posts() )->insert( array( 'post_title' => '标题', 'post_type' => 'post' ) );

		assertSame( 1, count( $probe->changes ), '一次插入应只递增一次代际' );
		assertSame( GenerationKeys::table( $config->cachePrefix, 'posts' ), $probe->changes[0] );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '更新改动行时递增、条件未命中时不递增', function (): void {
	$probe = new InvalidationProbe();
	CacheBackendFactory::setBackend( $probe );
	$config = cacheFixture( 'db_a' );
	useConfig( $config );
	invalDb();

	try {
		$posts = new Posts();
		$id    = $posts->insert( array( 'post_title' => 'a' ) );
		$probe->changes = array();

		$posts->update( array( 'post_title' => 'b' ), array( 'ID' => $id ) );
		assertSame( 1, count( $probe->changes ), '更新命中一行应递增一次' );
		assertSame( GenerationKeys::table( $config->cachePrefix, 'posts' ), $probe->changes[0] );

		$probe->changes = array();
		$posts->update( array( 'post_title' => 'c' ), array( 'ID' => 999999 ) );
		assertSame( 0, count( $probe->changes ), '更新未命中不应递增' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '删除命中时递增、未命中时不递增', function (): void {
	$probe = new InvalidationProbe();
	CacheBackendFactory::setBackend( $probe );
	$config = cacheFixture( 'db_a' );
	useConfig( $config );
	invalDb();

	try {
		$posts = new Posts();
		$id    = $posts->insert( array( 'post_title' => 'a' ) );
		$probe->changes = array();

		$posts->delete( array( 'ID' => $id ) );
		assertSame( 1, count( $probe->changes ), '删除命中应递增一次' );
		assertSame( GenerationKeys::table( $config->cachePrefix, 'posts' ), $probe->changes[0] );

		$probe->changes = array();
		$posts->delete( array( 'ID' => 999999 ) );
		assertSame( 0, count( $probe->changes ), '删除未命中不应递增' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '原子加减命中时递增、未命中或下限不满足时不递增', function (): void {
	$probe = new InvalidationProbe();
	CacheBackendFactory::setBackend( $probe );
	$config = cacheFixture( 'db_a' );
	useConfig( $config );
	invalDb();

	try {
		$posts = new Posts();
		$id    = $posts->insert( array( 'post_title' => 'a' ) );
		$probe->changes = array();

		$posts->incMultiple( array( 'ID' => $id ), array( 'comment_count' => 1 ) );
		assertSame( 1, count( $probe->changes ), '加减命中应递增一次' );
		assertSame( GenerationKeys::table( $config->cachePrefix, 'posts' ), $probe->changes[0] );

		$probe->changes = array();
		$posts->incMultiple( array( 'ID' => 999999 ), array( 'comment_count' => 1 ) );
		assertSame( 0, count( $probe->changes ), '加减未命中主键不应递增' );

		$probe->changes = array();
		$posts->incMultiple( array( 'ID' => $id ), array( 'comment_count' => 1 ), array( 'comment_count' => 1000 ) );
		assertSame( 0, count( $probe->changes ), '下限不满足导致零影响行时不应递增' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '不同表的写各自递增对应表代际键', function (): void {
	$probe = new InvalidationProbe();
	CacheBackendFactory::setBackend( $probe );
	$config = cacheFixture( 'db_a' );
	useConfig( $config );
	invalDb();

	try {
		( new Terms() )->insert( array( 'name' => '分类', 'slug' => 'cat' ) );
		assertSame( GenerationKeys::table( $config->cachePrefix, 'terms' ), $probe->changes[0] );

		$probe->changes = array();
		( new Users() )->insert( array( 'user_login' => 'alice' ) );
		assertSame( GenerationKeys::table( $config->cachePrefix, 'users' ), $probe->changes[0] );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '写后失效使用当前域名的代际键，不串其它域名', function (): void {
	$probe = new InvalidationProbe();
	CacheBackendFactory::setBackend( $probe );
	invalDb();

	$configA = cacheFixture( 'db_a' );
	$configB = cacheFixture( 'db_b' );
	assertNotSame( $configA->cachePrefix, $configB->cachePrefix, '两个库的缓存前缀应不同' );

	try {
		useConfig( $configA );
		( new Posts() )->insert( array( 'post_title' => 'a' ) );
		assertSame( GenerationKeys::table( $configA->cachePrefix, 'posts' ), $probe->changes[0] );

		// 同一进程切到另一域名配置：失效应跟随当前配置，落在另一个前缀上。
		useConfig( $configB );
		$probe->changes = array();
		( new Posts() )->insert( array( 'post_title' => 'b' ) );
		assertSame( GenerationKeys::table( $configB->cachePrefix, 'posts' ), $probe->changes[0], '应递增当前域名的代际键' );
		assertNotSame( GenerationKeys::table( $configA->cachePrefix, 'posts' ), $probe->changes[0], '不应复用上一个域名的键' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

