<?php
declare( strict_types=1 );

use App\Cache\CacheBackend;
use App\Cache\CacheBackendFactory;
use App\Cache\GenerationKeys;
use App\Cache\ObjectCache;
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
	App\DB\RequestRowCache::reset();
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

/** 声明 user_login 为唯一字段，用于验证 $uniqueKeys 的行级精确缓存。 */
final class UniqueLoginUsers extends \App\DB\Row {
	protected string $table      = 'users';
	protected string $object     = 'user';
	protected string $primaryKey = 'ID';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( 'user_login' );

	/** @var array<int, string> */
	protected array $required = array( 'user_login' );
}

/** 声明单字段 + 复合元组混合的唯一键，对齐 wnd object_cache_fields 的 ['id', ['f1','f2']] 形态。 */
final class CompositeKeyUsers extends \App\DB\Row {
	protected string $table      = 'users';
	protected string $object     = 'user';
	protected string $primaryKey = 'ID';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( 'user_login', array( 'user_login', 'user_email' ) );

	/** @var array<int, string> */
	protected array $required = array( 'user_login' );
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

test( '行读请求内缓存：get / getBy / select 相同读不查库，写库成功后读到最新值', function (): void {
	invalDb();

	$posts = new Posts();
	$id    = $posts->insert( array( 'post_title' => 'v1' ) );

	assertSame( 'v1', $posts->get( $id )['post_title'] );
	assertSame( 'v1', $posts->get( $id )['post_title'], '重复 get 应命中请求内缓存' );
	assertSame( 'v1', $posts->getBy( 'ID', $id )['post_title'], '不同键的 getBy 是另一次读，仍应读到同值' );
	assertSame( 'v1', $posts->select( array( 'ID' => $id ) )[0]['post_title'], 'select 同样走请求内缓存' );

	$posts->update( array( 'post_title' => 'v2' ), array( 'ID' => $id ) );
	assertSame( 'v2', $posts->get( $id )['post_title'], '写库成功后请求缓存应已清空' );

	$posts->delete( array( 'ID' => $id ) );
	assertSame( null, $posts->get( $id ), '删除后应读到 null 而不是缓存行' );

	// worker 模式的跨请求释放：每请求开头由 Application 清空，重置后同样读到库内最新值。
	App\DB\RequestRowCache::reset();
	$posts2 = new Posts();
	$id2    = $posts2->insert( array( 'post_title' => 'fresh' ) );
	assertSame( 'fresh', $posts2->get( $id2 )['post_title'] );
} );

test( '请求内缓存键忽略 where 顶层字段排列顺序', function (): void {
	$forward = \App\DB\RequestRowCache::key(
		'row',
		array( 'post_type' => 'post', 'post_status' => 'publish' ),
		null
	);
	$reverse = \App\DB\RequestRowCache::key(
		'row',
		array( 'post_status' => 'publish', 'post_type' => 'post' ),
		null
	);

	assertSame( $forward, $reverse );
} );

test( '写库成功后清空请求内对象缓存，避免 loader runtime 留旧值', function (): void {
	useConfig( cacheFixture( 'db_a' ) );
	invalDb();
	ObjectCache::resetRuntime();

	$users = new UniqueLoginUsers();
	$id    = $users->insert( array( 'user_login' => 'alice', 'user_email' => 'a@x' ) );
	ObjectCache::setRuntime( $id, 'wkr_user_meta', array( 'description' => array( 'v1' ) ) );

	$found = false;
	assertSame( array( 'description' => array( 'v1' ) ), ObjectCache::getRuntime( $id, 'wkr_user_meta', $found ) );
	assertTrue( $found );

	$users->update( array( 'user_email' => 'a2@x' ), array( 'ID' => $id ) );

	ObjectCache::getRuntime( $id, 'wkr_user_meta', $found );
	assertFalse( $found, 'Row 写库后请求内 loader 缓存应清空' );
} );

test( '非主键条件的读同样缓存，写库后失效并反映全表最新状态', function (): void {
	invalDb();

	$posts = new Posts();
	$id    = $posts->insert( array( 'post_title' => 'first' ) );
	$posts->insert( array( 'post_title' => 'second' ) );

	// 相同条件重复读：命中请求内缓存，不再查库（条目结果一致）。
	assertSame(
		$posts->select( array( 'post_type' => 'post' ) ),
		( new Posts() )->select( array( 'post_type' => 'post' ) ),
		'非主键条件读也走请求内缓存'
	);

	// 按主键改第二行：非主键条目全表敏感，任何写都清，重查可见改名。
	$posts->update( array( 'post_title' => 'renamed' ), array( 'ID' => $id + 1 ) );
	$titles = array_column( ( new Posts() )->select( array( 'post_type' => 'post' ) ), 'post_title', 'ID' );
	assertSame( 'renamed', $titles[ $id + 1 ], '写库后非主键缓存条目已失效，读到最新值' );

	// 主键等值读仍能精确失效：改它本身才清，改别的行不清。
	assertSame( 'first', ( new Posts() )->get( $id )['post_title'], '主键读未受其它行写入影响' );
	$posts->update( array( 'post_title' => 'mine' ), array( 'ID' => $id ) );
	assertSame( 'mine', ( new Posts() )->get( $id )['post_title'], '主键写精确清掉该行条目' );
} );

test( '声明 $uniqueKeys 后唯一字段读行级精确缓存', function (): void {
	invalDb();

	$users = new UniqueLoginUsers();
	$users->insert( array( 'user_login' => 'alice', 'user_email' => 'a@x' ) );

	// 唯一字段读命中并缓存。
	assertSame( 'a@x', $users->getBy( 'user_login', 'alice' )['user_email'] );
	assertSame( 'a@x', ( new UniqueLoginUsers() )->getBy( 'user_login', 'alice' )['user_email'], '唯一字段读走请求内缓存' );

	// 改该行（按主键）：该行条目失效，读回最新值。
	$users->update( array( 'user_email' => 'a2@x' ), array( 'ID' => 1 ) );
	assertSame( 'a2@x', ( new UniqueLoginUsers() )->getBy( 'user_login', 'alice' )['user_email'], '主键写清掉唯一字段读的条目' );

	// 未声明唯一字段的表读不受影响：posts 的非主键读依旧整表敏感。
	$posts = new Posts();
	$posts->insert( array( 'post_title' => 'p1' ) );
	$posts->select( array( 'post_type' => 'post' ) );
	$posts->insert( array( 'post_title' => 'p2' ) );
	assertSame( 2, count( ( new Posts() )->select( array( 'post_type' => 'post' ) ) ), '非唯一字段读在任何写后整表失效' );
} );

test( '唯一字段空读条目被同值的后续插入失效', function (): void {
	invalDb();

	$users = new UniqueLoginUsers();

	// 查不存在的登录名：空结果条目记录 uniq。
	assertSame( null, $users->getBy( 'user_login', 'bob' ) );

	// 插入该登录名：空读条目按写入值失效，重查读到新行。
	$users->insert( array( 'user_login' => 'bob', 'user_email' => 'b@x' ) );
	assertSame( 'b@x', ( new UniqueLoginUsers() )->getBy( 'user_login', 'bob' )['user_email'], '同值插入后空读条目已失效' );
} );

test( '复合唯一元组：全字段等值读行级精确缓存', function (): void {
	invalDb();

	$users = new CompositeKeyUsers();
	$users->insert( array( 'user_login' => 'carol', 'user_email' => 'c@x' ) );

	// 元组全字段等值（字段顺序无关）：命中并缓存。
	assertSame(
		'c@x',
		( new CompositeKeyUsers() )->find( array( 'user_login' => 'carol', 'user_email' => 'c@x' ) )['user_email'],
		'元组读首次查库并缓存'
	);
	assertSame(
		'c@x',
		( new CompositeKeyUsers() )->find( array( 'user_email' => 'c@x', 'user_login' => 'carol' ) )['user_email'],
		'元组读字段顺序无关，命中同一缓存条目'
	);

	// 按主键改该行：元组条目失效，读到新值。
	$users->update( array( 'user_email' => 'c2@x' ), array( 'ID' => 1 ) );
	$after = ( new CompositeKeyUsers() )->find( array( 'user_login' => 'carol', 'user_email' => 'c2@x' ) );
	assertSame( 'c2@x', $after['user_email'] ?? null, '主键写清掉元组读的条目' );

	// 只给元组的一部分字段：不构成唯一身份，不享受行级缓存精度——但行为仍正确。
	$users->insert( array( 'user_login' => 'dave', 'user_email' => 'd@x' ) );
	assertSame( null, $users->getBy( 'user_login', 'nobody' ), '部分字段读行为正确' );
} );

test( '表类声明 uniqueKeys 后等值读真实生效：重复读零查询', function (): void {
	// 复用 11 号文件的夹具：logging 开启才能按 queryCount 断言。
	$wpdb = usersQueryFixture();

	$users = new \App\DB\Table\Users();
	$users->insert( array( 'user_login' => 'alice', 'user_email' => 'a@x' ) );

	$before = $wpdb->medoo()->queryCount();
	$first  = $users->getBy( 'user_login', 'alice' );
	assertSame( $before + 1, $wpdb->medoo()->queryCount(), '首次读查库一次' );

	// 重复读同一唯一键：命中请求内缓存，不再查库。
	$repeat = ( new \App\DB\Table\Users() )->getBy( 'user_login', 'alice' );
	assertSame( $before + 1, $wpdb->medoo()->queryCount(), '重复读零查询，声明已生效' );
	assertSame( $first['user_email'], $repeat['user_email'] );

	// 按主键更新该行：缓存条目失效，重查读到最新值。
	$id = $users->insert( array( 'user_login' => 'alice2', 'user_email' => 'tmp@x' ) );
	$users->update( array( 'user_email' => 'a2@x' ), array( 'ID' => $id ) );
	assertSame( 'a2@x', ( new \App\DB\Table\Users() )->getBy( 'user_login', 'alice2' )['user_email'], '写库后条目已失效' );
} );
