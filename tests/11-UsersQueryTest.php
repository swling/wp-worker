<?php
declare( strict_types=1 );

use App\Config;
use App\DB\Database;
use App\DB\LoggedMedoo;
use App\DB\RequestRowCache;
use App\Http\Request;
use App\Router;
use App\DB\Table\Wpdb;
use App\DB\Query\UsersQuery;
use App\Api\Query\UsersQueryParamsParser;

/**
 * 独立的 users 查询夹具：SQLite 内存库建完整 users 列，验证敏感列不外泄。
 *
 * @return Wpdb
 */
function usersQueryFixture(): Wpdb {
	RequestRowCache::reset();
	$medoo = new LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'prefix'   => 'wp_',
			'logging'  => true,
		)
	);

	$wpdb            = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	$GLOBALS['wpdb'] = $wpdb;
	wp_cache_flush_runtime();

	$medoo->exec( 'CREATE TABLE wp_users (
		ID INTEGER PRIMARY KEY,
		user_login TEXT DEFAULT "",
		user_nicename TEXT DEFAULT "",
		user_email TEXT DEFAULT "",
		user_url TEXT DEFAULT "",
		user_registered TEXT DEFAULT "",
		user_pass TEXT DEFAULT "secret_hash",
		user_activation_key TEXT DEFAULT "activation_key",
		display_name TEXT DEFAULT ""
	)' );
	$medoo->exec( 'CREATE TABLE wp_usermeta (
		umeta_id INTEGER PRIMARY KEY,
		user_id INTEGER,
		meta_key TEXT,
		meta_value TEXT
	)' );

	$users = array(
		array( 'ID' => 7, 'user_login' => 'alice', 'user_nicename' => 'alice', 'user_email' => 'alice@example.com', 'user_registered' => '2026-03-01 00:00:00', 'display_name' => 'Alice Zhang' ),
		array( 'ID' => 8, 'user_login' => 'bob', 'user_nicename' => 'bob', 'user_email' => 'bob@example.com', 'user_registered' => '2026-02-02 00:00:00', 'display_name' => 'Bob Li' ),
		array( 'ID' => 9, 'user_login' => 'carol', 'user_nicename' => 'carol', 'user_email' => 'carol@example.com', 'user_registered' => '2026-04-01 00:00:00', 'display_name' => 'Carol Wu' ),
	);

	foreach ( $users as $user ) {
		$medoo->insert( 'users', $user );
	}

	$metas = array(
		array( 7, 'locale', 'zh_CN' ),
		array( 7, 'level', '5' ),
		array( 8, 'locale', 'zh_CN' ),
		array( 8, 'level', '3' ),
		array( 9, 'locale', 'en_US' ),
		array( 9, 'level', '7' ),
	);

	foreach ( $metas as $meta ) {
		$medoo->insert( 'usermeta', array( 'user_id' => $meta[0], 'meta_key' => $meta[1], 'meta_value' => $meta[2] ) );
	}

	return $wpdb;
}

/**
 * @return array<int, int>
 */
function usersQueryIds( array $rows ): array {
	return array_map( 'intval', array_column( $rows, 'ID' ) );
}

/**
 * 执行 users 接口并取回响应信封；Redis 关闭以绕过 QueryCache。
 *
 * @param array<string, mixed> $query 查询串参数
 * @return array<string, mixed> 解码后的响应
 */
function usersApiResponse( array $query ): array {
	$config = Config::fromArray( array(
		'db'    => array(
			'type'     => 'mysql',
			'host'     => '127.0.0.1',
			'database' => 'db_a',
			'username' => 'test_user',
			'password' => 'test_password',
			'charset'  => 'utf8mb4',
			'prefix'   => 'wp_',
		),
		'app'   => array(),
		'cache' => array( 'enabled' => false, 'prefix' => 'wkr:', 'ttl' => 300 ),
	) );
	useConfig( $config );

	$_GET                      = $query;
	$_SERVER['REQUEST_URI']    = '/api/query/users';
	$_SERVER['REQUEST_METHOD'] = 'GET';

	$request  = Request::fromGlobals();
	$response = ( new Router( new Database( $config ) ) )->dispatch( $request );

	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = ob_get_clean();
	error_reporting( $level );

	$decoded = json_decode( (string) $body, true );

	return is_array( $decoded ) ? $decoded : array();
}

test( 'UsersQuery：字段条件 include / exclude / 主键 / 字符串列', static function (): void {
	usersQueryFixture();
	$query = new UsersQuery();

	assertSame( array( 9, 8, 7 ), usersQueryIds( $query->query() ), '默认按 ID DESC' );
	assertSame( array( 7 ), usersQueryIds( $query->query( array( 'p' => 7 ) ) ) );
	assertSame( array( 9, 8 ), usersQueryIds( $query->query( array( 'include' => array( 8, 9 ) ) ) ) );
	assertSame( array( 9, 8 ), usersQueryIds( $query->query( array( 'exclude' => array( 7 ) ) ) ) );
	assertSame( array( 7 ), usersQueryIds( $query->query( array( 'user_login' => 'alice' ) ) ) );
	assertSame( array( 8 ), usersQueryIds( $query->query( array( 'user_email' => 'bob@example.com' ) ) ) );
	assertSame( array( 9 ), usersQueryIds( $query->query( array( 'display_name' => 'Carol Wu' ) ) ) );
	assertSame( array(), usersQueryIds( $query->query( array( 'include' => array() ) ) ) );
} );

test( 'UsersQuery：搜索匹配登录名 / 邮箱 / 显示名', static function (): void {
	usersQueryFixture();
	$query = new UsersQuery();

	assertSame( array( 7 ), usersQueryIds( $query->query( array( 's' => 'alice' ) ) ) );
	assertSame( array( 9, 8, 7 ), usersQueryIds( $query->query( array( 's' => 'example' ) ) ) );
	assertSame( array( 8 ), usersQueryIds( $query->query( array( 's' => 'Bob' ) ) ) );
} );

test( 'UsersQuery：meta_query 与 date_query', static function (): void {
	usersQueryFixture();
	$query = new UsersQuery();

	assertSame( array( 9 ), usersQueryIds( $query->query( array(
		'meta_query' => array( array( 'key' => 'locale', 'value' => 'en_US' ) ),
	) ) ) );
	assertSame( array( 9, 8, 7 ), usersQueryIds( $query->query( array(
		'meta_query' => array( array( 'key' => 'locale', 'compare' => 'EXISTS' ) ),
	) ) ) );
	assertSame( array( 9 ), usersQueryIds( $query->query( array(
		'date_query' => array( array( 'after' => '2026-03-15 00:00:00' ) ),
	) ) ) );
} );

test( 'UsersQuery：输出列收窄，不含敏感字段', static function (): void {
	$wpdb = usersQueryFixture();
	$rows = ( new UsersQuery() )->query( array( 'p' => 7 ) );

	assertSame( array( 7 ), usersQueryIds( $rows ) );
	assertFalse( array_key_exists( 'user_pass', $rows[0] ) );
	assertFalse( array_key_exists( 'user_activation_key', $rows[0] ) );
	assertSame( 'secret_hash', $wpdb->medoo()->get( 'users', 'user_pass', array( 'ID' => 7 ) ) );
} );

test( 'UsersQuery：批量预取 usermeta 与缓存开关', static function (): void {
	$allow = static fn (): array => array( 'locale', 'level' );
	add_filter( 'wkr_users_public_meta', $allow );

	try {
		$wpdb   = usersQueryFixture();
		$query  = new UsersQuery();
		$before = $wpdb->medoo()->queryCount();
		$rows   = $query->query( array( 'posts_per_page' => -1, 'order' => 'ASC' ) );
		$after  = $wpdb->medoo()->queryCount();

		assertSame( array( 7, 8, 9 ), usersQueryIds( $rows ) );
		assertSame( 2, $after - $before, 'users、usermeta 各一条 SQL' );

		$reads = $wpdb->medoo()->queryCount();
		assertSame( array( 'locale' => array( 'zh_CN' ), 'level' => array( '5' ) ), $query->attachMeta( $rows )[0]['meta'] );
		assertSame( $reads, $wpdb->medoo()->queryCount(), '预取命中后不再查库' );

		// 关闭开关后跳过预取，读取端按 user 单查回填，输出仍含白名单内的 meta。
		$wpdb        = usersQueryFixture();
		$query       = new UsersQuery();
		$before      = $wpdb->medoo()->queryCount();
		$noCacheRows = $query->query( array( 'posts_per_page' => -1, 'order' => 'ASC', 'update_user_meta_cache' => false ) );
		assertSame( $before + 1, $wpdb->medoo()->queryCount(), '关闭预取只查 users' );
		assertSame( array( 'locale' => array( 'zh_CN' ), 'level' => array( '5' ) ), $query->attachMeta( $noCacheRows )[0]['meta'] );
		assertSame( $before + 4, $wpdb->medoo()->queryCount(), '3 个 user 各单查一次回填' );
	} finally {
		remove_filter( 'wkr_users_public_meta', $allow );
	}
} );

test( 'UsersQuery：前置参数钩子在执行前改写参数', static function (): void {
	$wpdb  = usersQueryFixture();
	$query = new UsersQuery();
	$seen  = array();
	$pre   = static function ( array $args ) use ( &$seen ): array {
		$seen[] = $args;

		$args['user_login']             = 'alice';
		$args['update_user_meta_cache'] = false;

		return $args;
	};

	add_filter( 'wkr_users_pre_query', $pre );

	try {
		$before = $wpdb->medoo()->queryCount();
		$rows   = $query->query();
		$sqls   = $wpdb->medoo()->queryCount() - $before;
	} finally {
		remove_filter( 'wkr_users_pre_query', $pre );
	}

	assertSame( array( 7 ), usersQueryIds( $rows ) );
	assertSame( 'DESC', $seen[0]['order'], '钩子收到的是合并默认值后的参数' );
	assertSame( 1, $sqls, '改写后的缓存开关跳过 usermeta 预取' );
} );

test( 'UserMeta::queryByFieldIds：options 指定列与排序方向', static function (): void {
	usersQueryFixture();
	$metas = new App\DB\Table\UserMeta();

	$rows = $metas->queryByFieldIds(
		'user_id',
		array( 7, 8, 7 ),
		array(
			'columns' => array( 'user_id', 'meta_key', 'meta_value' ),
			'order'   => 'ASC',
		)
	);

	assertSame( 4, count( $rows ), '重复 ID 去重后 user 7 与 8 共 4 行 meta' );

	$keys = array_keys( $rows[0] );
	sort( $keys );
	assertSame( array( 'meta_key', 'meta_value', 'user_id' ), $keys, '列白名单不含 umeta_id' );
	assertSame(
		array( 'user_id' => 7, 'meta_key' => 'locale', 'meta_value' => 'zh_CN' ),
		array( 'user_id' => $rows[0]['user_id'], 'meta_key' => $rows[0]['meta_key'], 'meta_value' => $rows[0]['meta_value'] ),
		'ASC 时首行为最早插入的 meta'
	);

	assertThrows( InvalidArgumentException::class, static fn () => $metas->queryByFieldIds( 'user_id', array( 7 ), array( 'order' => 'SIDEWAYS' ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $metas->queryByFieldIds( 'user_id', array( 7 ), array( 'columns' => 'user_id' ) ) );
} );

test( 'UserDataLoader：同一 meta_key 多值按插入顺序，首个值不反转', static function (): void {
	$allow = static fn (): array => array( 'locale' );
	add_filter( 'wkr_users_public_meta', $allow );

	try {
		$wpdb  = usersQueryFixture();
		$query = new UsersQuery();

		// user 7 的 locale 原本只有 zh_CN，再插一条 en_US，umeta_id 更大。
		$wpdb->medoo()->insert( 'usermeta', array( 'user_id' => 7, 'meta_key' => 'locale', 'meta_value' => 'en_US' ) );

		$rows = $query->query( array( 'p' => 7 ) );
		$meta = $query->attachMeta( $rows )[0]['meta'];

		assertSame( array( 'locale' => array( 'zh_CN', 'en_US' ) ), $meta );
		assertSame( 'zh_CN', $meta['locale'][0], '首个值应为最早插入的一条（ASC）' );
	} finally {
		remove_filter( 'wkr_users_public_meta', $allow );
	}
} );

test( 'MetaDataLoader：白名单收窄、批量预取与单个回填', static function (): void {
	$wpdb = usersQueryFixture();

	$loader = new App\DB\Loader\MetaDataLoader(
		new App\DB\Table\UserMeta(),
		array(
			'field'       => 'user_id',
			'cache_group' => 'wkr_test_meta',
			'filter'      => 'wkr_test_public_meta',
		)
	);

	$allow = static fn (): array => array( 'locale' );
	add_filter( 'wkr_test_public_meta', $allow );

	try {
		$before = $wpdb->medoo()->queryCount();
		$loader->prime( array( 7, 8 ) );
		assertSame( $before + 1, $wpdb->medoo()->queryCount(), '批量预取一条 IN 查询' );

		$reads = $wpdb->medoo()->queryCount();
		assertSame( array( 'locale' => array( 'zh_CN' ) ), $loader->meta( 7 ), '只输出白名单内的键' );
		assertSame( 'zh_CN', $loader->meta( 7, 'locale' ) );
		assertSame( null, $loader->meta( 7, 'level' ), 'level 不在白名单视为不存在' );
		assertSame( $reads, $wpdb->medoo()->queryCount(), '预取命中后不再查库' );

		assertSame( array( 'locale' => array( 'en_US' ) ), $loader->meta( 9 ), '未预取单查回填' );
		assertSame( $before + 2, $wpdb->medoo()->queryCount(), '未预取时单查一次' );
	} finally {
		remove_filter( 'wkr_test_public_meta', $allow );
	}
} );

test( 'MetaDataLoader：配置项缺失抛参数异常', static function (): void {
	usersQueryFixture();

	assertThrows( InvalidArgumentException::class, static fn () => new App\DB\Loader\MetaDataLoader( new App\DB\Table\UserMeta(), array() ) );
} );

test( 'UsersQueryParamsParser：短别名、前缀与布尔字符串', static function (): void {
	assertSame(
		array(
			's'               => 'Alice',
			'paged'           => 2,
			'posts_per_page'  => 5,
			'order'           => 'ASC',
			'update_user_meta_cache' => false,
		),
		UsersQueryParamsParser::parse( array(
			'search'                 => 'Alice',
			'pages'                  => '2',
			'number'                 => '5',
			'order'                  => 'asc',
			'update_user_meta_cache' => 'false',
		) )
	);

	$args = UsersQueryParamsParser::parse( array(
		'_meta_locale'   => 'zh_CN',
		'_meta_level'    => 'exists',
		'_user_include'  => '7,8,9',
		'_user_unknown'  => 'ignored',
	) );

	assertSame( array( 'key' => 'locale', 'value' => 'zh_CN', 'compare' => '=' ), $args['meta_query'][0] );
	assertSame( array( 'key' => 'level', 'compare' => 'EXISTS' ), $args['meta_query'][1] );
	assertSame( array( 7, 8, 9 ), $args['include'] );
	assertFalse( array_key_exists( 'unknown', $args ) );
} );

test( 'UsersQueryParamsParser：JSON 结构化参数与非法值', static function (): void {
	$dateQuery = array( array( 'after' => '2026-01-01 00:00:00' ) );
	$args      = UsersQueryParamsParser::parse( array(
		'meta_query'    => json_encode( array( array( 'key' => 'locale', 'value' => 'en_US' ) ) ),
		'date_query'    => json_encode( $dateQuery ),
		'unknown_param' => 'ignored',
	) );

	assertSame( array( array( 'key' => 'locale', 'value' => 'en_US' ) ), $args['meta_query'] );
	assertSame( $dateQuery, $args['date_query'] );
	assertFalse( array_key_exists( 'unknown_param', $args ) );

	assertThrows( InvalidArgumentException::class, static fn () => UsersQueryParamsParser::parse( array( 'meta_query' => 'not json' ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => UsersQueryParamsParser::parse( array( 'include' => '1,a' ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => UsersQueryParamsParser::parse( array( 'order' => 'SIDEWAYS' ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => UsersQueryParamsParser::parse( array( 'orderby' => 'user_login; DROP TABLE' ) ) );
} );

test( 'Users 接口：列表分页、meta 与搜索', static function (): void {
	usersQueryFixture();

	$first  = usersApiResponse( array( 'per_page' => '2', 'page' => '1' ) );
	$second = usersApiResponse( array( 'per_page' => '2', 'page' => '2' ) );

	assertSame( 200, $first['status'] );
	assertSame( array( 9, 8 ), array_column( $first['data']['items'], 'ID' ) );
	assertTrue( $first['data']['has_more'] );
	assertSame( 1, $first['data']['page'] );
	assertSame( 2, $first['data']['per_page'] );
	assertSame( array( 7 ), array_column( $second['data']['items'], 'ID' ) );
	assertFalse( $second['data']['has_more'] );
	assertSame( array(), $first['data']['items'][0]['meta'], '默认不公开任何 meta' );

	$search = usersApiResponse( array( 'search' => 'Bob' ) );
	assertSame( array( 8 ), array_column( $search['data']['items'], 'ID' ) );
	assertFalse( array_key_exists( 'user_pass', $search['data']['items'][0] ) );
} );

test( 'Users 接口：白名单决定公开哪些 meta', static function (): void {
	$allow = static fn (): array => array( 'locale' );
	add_filter( 'wkr_users_public_meta', $allow );

	try {
		usersQueryFixture();

		$first = usersApiResponse( array( 'per_page' => '1', 'page' => '1' ) )['data']['items'][0];
		assertSame( array( 'locale' => array( 'en_US' ) ), $first['meta'] );
		assertFalse( array_key_exists( 'level', $first['meta'] ) );
	} finally {
		remove_filter( 'wkr_users_public_meta', $allow );
	}
} );

test( 'Users 接口：_meta_ 前缀与非法参数返回 400', static function (): void {
	usersQueryFixture();

	$meta = usersApiResponse( array( '_meta_locale' => 'zh_CN' ) );
	assertSame( array( 8, 7 ), array_column( $meta['data']['items'], 'ID' ) );

	foreach ( array(
		array( 'meta_query' => 'not json' ),
		array( 'page' => '0' ),
		array( 'orderby' => 'ID; DROP TABLE' ),
	) as $bad ) {
		$response = usersApiResponse( $bad );
		assertSame( 400, $response['status'] );
		assertSame( 'invalid_query', $response['error']['code'] );
	}
} );
