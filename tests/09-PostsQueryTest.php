<?php
declare( strict_types=1 );

use App\DB\LoggedMedoo;
use App\DB\Table\Wpdb;
use App\DB\Query\AbstractQuery;
use App\DB\Query\DateQuery;
use App\DB\Query\MetaQuery;
use App\DB\Query\OrderQuery;
use App\DB\Loader\PostDataLoader;
use App\DB\Query\PostsFieldQuery;
use App\DB\Query\PostsQuery;
use App\DB\Query\QueryBindings;

/**
 * posts 查询类测试：用 SQLite 内存库跑通真实 SQL，不依赖本机 MySQL。
 *
 * @return Wpdb
 */
function postsQueryFixture(): Wpdb {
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
	App\DB\RequestRowCache::reset();

	$medoo->exec( 'CREATE TABLE wp_posts (
		ID INTEGER PRIMARY KEY,
		post_author INTEGER DEFAULT 0,
		post_date TEXT DEFAULT "",
		post_date_gmt TEXT DEFAULT "",
		post_content TEXT DEFAULT "",
		post_title TEXT DEFAULT "",
		post_excerpt TEXT DEFAULT "",
		post_status TEXT DEFAULT "publish",
		comment_status TEXT DEFAULT "open",
		ping_status TEXT DEFAULT "open",
		post_password TEXT DEFAULT "",
		post_name TEXT DEFAULT "",
		to_ping TEXT DEFAULT "",
		pinged TEXT DEFAULT "",
		post_modified TEXT DEFAULT "",
		post_modified_gmt TEXT DEFAULT "",
		post_content_filtered TEXT DEFAULT "",
		post_parent INTEGER DEFAULT 0,
		guid TEXT DEFAULT "",
		menu_order INTEGER DEFAULT 0,
		post_type TEXT DEFAULT "post",
		post_mime_type TEXT DEFAULT "",
		comment_count INTEGER DEFAULT 0
	)' );
	$medoo->exec( 'CREATE TABLE wp_terms ( term_id INTEGER PRIMARY KEY, name TEXT, slug TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_term_taxonomy (
		term_taxonomy_id INTEGER PRIMARY KEY,
		term_id INTEGER,
		taxonomy TEXT,
		parent INTEGER DEFAULT 0
	)' );
	$medoo->exec( 'CREATE TABLE wp_term_relationships (
		object_id INTEGER,
		term_taxonomy_id INTEGER,
		PRIMARY KEY ( object_id, term_taxonomy_id )
	)' );
	$medoo->exec( 'CREATE TABLE wp_postmeta (
		meta_id INTEGER PRIMARY KEY,
		post_id INTEGER,
		meta_key TEXT,
		meta_value TEXT
	)' );
	$medoo->exec( 'CREATE TABLE wp_users (
		ID INTEGER PRIMARY KEY,
		user_login TEXT,
		user_registered TEXT
	)' );
	$medoo->exec( 'CREATE TABLE wp_usermeta (
		umeta_id INTEGER PRIMARY KEY,
		user_id INTEGER,
		meta_key TEXT,
		meta_value TEXT
	)' );
	$medoo->exec( 'CREATE TABLE wp_comments (
		comment_ID INTEGER PRIMARY KEY,
		comment_post_ID INTEGER,
		comment_author TEXT,
		comment_date TEXT
	)' );
	$medoo->exec( 'CREATE TABLE wp_commentmeta (
		meta_id INTEGER PRIMARY KEY,
		comment_id INTEGER,
		meta_key TEXT,
		meta_value TEXT
	)' );

	$posts = array(
		array( 'ID' => 1, 'post_title' => 'Alpha', 'post_author' => 2, 'post_name' => 'alpha', 'menu_order' => 3, 'post_date' => '2026-01-01 00:00:00', 'post_modified' => '2026-06-01 00:00:00', 'post_password' => 'secret_hash', 'to_ping' => 'https://ping.example.com', 'post_content_filtered' => 'raw' ),
		array( 'ID' => 2, 'post_title' => 'Beta', 'post_author' => 3, 'post_name' => 'beta', 'menu_order' => 1, 'post_parent' => 1, 'post_date' => '2026-01-02 00:00:00', 'post_modified' => '2026-06-02 00:00:00' ),
		array( 'ID' => 3, 'post_title' => 'Gamma', 'post_author' => 2, 'post_name' => 'gamma', 'menu_order' => 2, 'post_type' => 'page', 'post_date' => '2026-01-03 00:00:00', 'post_modified' => '2026-06-03 00:00:00' ),
		array( 'ID' => 4, 'post_title' => 'Draft Alpha', 'post_author' => 3, 'post_name' => 'draft-alpha', 'post_status' => 'draft', 'menu_order' => 0, 'post_date' => '2026-01-04 00:00:00', 'post_modified' => '2026-06-04 00:00:00' ),
		array( 'ID' => 5, 'post_title' => 'A_B% literal', 'post_author' => 4, 'post_name' => 'literal', 'menu_order' => 0, 'post_date' => '2026-01-05 00:00:00', 'post_modified' => '2026-06-05 00:00:00' ),
	);

	foreach ( $posts as $post ) {
		$medoo->insert( 'posts', $post );
	}

	// default 主题对含 radio 的查询按 total_views 排序，会 INNER JOIN 统计表；
	// 模拟 wnd-frontend 为每篇文章建统计行的行为，保证文章不被 JOIN 过滤掉。
	$medoo->exec( 'CREATE TABLE wp_wnd_analyses (
		ID INTEGER PRIMARY KEY AUTOINCREMENT,
		post_id INTEGER UNIQUE,
		total_views INTEGER DEFAULT 0,
		today_views INTEGER DEFAULT 0,
		week_views INTEGER DEFAULT 0,
		month_views INTEGER DEFAULT 0,
		last_viewed_date TEXT DEFAULT "1970-01-01"
	)' );
	foreach ( $posts as $post ) {
		$medoo->insert( 'wnd_analyses', array( 'post_id' => $post['ID'], 'total_views' => $post['ID'] * 10 ) );
	}

	foreach ( array( 10 => array( 'News', 'news' ), 11 => array( 'Featured', 'featured' ), 12 => array( 'PHP', 'php' ) ) as $id => $term ) {
		$medoo->insert( 'terms', array( 'term_id' => $id, 'name' => $term[0], 'slug' => $term[1] ) );
	}

	foreach ( array( 100 => array( 10, 'category' ), 101 => array( 11, 'category' ), 102 => array( 12, 'post_tag' ) ) as $id => $term ) {
		$medoo->insert( 'term_taxonomy', array( 'term_taxonomy_id' => $id, 'term_id' => $term[0], 'taxonomy' => $term[1] ) );
	}

	foreach ( array( array( 1, 100 ), array( 1, 101 ), array( 2, 101 ), array( 3, 102 ), array( 4, 100 ) ) as $relation ) {
		$medoo->insert( 'term_relationships', array( 'object_id' => $relation[0], 'term_taxonomy_id' => $relation[1] ) );
	}

	$metas = array(
		array( 1, 'color', 'blue' ),
		array( 1, 'price', '10' ),
		array( 2, 'color', 'red' ),
		array( 2, 'price', '20' ),
		array( 3, 'color', 'blue' ),
		array( 3, 'price', '30' ),
		array( 4, 'color', 'green' ),
	);

	foreach ( $metas as $meta ) {
		$medoo->insert( 'postmeta', array( 'post_id' => $meta[0], 'meta_key' => $meta[1], 'meta_value' => $meta[2] ) );
	}

	$users = array(
		array( 'ID' => 7, 'user_login' => 'alice', 'user_registered' => '2026-03-01 00:00:00' ),
		array( 'ID' => 8, 'user_login' => 'bob', 'user_registered' => '2026-02-02 00:00:00' ),
		array( 'ID' => 9, 'user_login' => 'carol', 'user_registered' => '2026-04-01 00:00:00' ),
	);

	foreach ( $users as $user ) {
		$medoo->insert( 'users', $user );
	}

	foreach ( array( array( 7, 'locale', 'zh_CN' ), array( 8, 'locale', 'zh_CN' ), array( 9, 'locale', 'en_US' ) ) as $meta ) {
		$medoo->insert( 'usermeta', array( 'user_id' => $meta[0], 'meta_key' => $meta[1], 'meta_value' => $meta[2] ) );
	}

	$comments = array(
		array( 'comment_ID' => 21, 'comment_post_ID' => 1, 'comment_author' => 'alice', 'comment_date' => '2026-05-01 00:00:00' ),
		array( 'comment_ID' => 22, 'comment_post_ID' => 1, 'comment_author' => 'bob', 'comment_date' => '2026-05-02 00:00:00' ),
		array( 'comment_ID' => 23, 'comment_post_ID' => 2, 'comment_author' => 'carol', 'comment_date' => '2026-05-03 00:00:00' ),
	);

	foreach ( $comments as $comment ) {
		$medoo->insert( 'comments', $comment );
	}

	foreach ( array( array( 21, 'rating', '5' ), array( 22, 'rating', '3' ), array( 23, 'rating', '5' ) ) as $meta ) {
		$medoo->insert( 'commentmeta', array( 'comment_id' => $meta[0], 'meta_key' => $meta[1], 'meta_value' => $meta[2] ) );
	}

	return $wpdb;
}

/**
 * @return array<int, int>
 */
function postsQueryIds( array $rows ): array {
	return array_map( 'intval', array_column( $rows, 'ID' ) );
}

test( '字段过滤：类型、状态、作者、父级、别名与主键', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();

	assertSame( array( 5, 2, 1 ), postsQueryIds( $query->query() ), '默认只取已发布的 post' );
	assertSame( array( 3 ), postsQueryIds( $query->query( array( 'post_type' => 'page' ) ) ) );
	assertSame( array( 4 ), postsQueryIds( $query->query( array( 'post_status' => 'draft' ) ) ) );
	assertSame( array( 1 ), postsQueryIds( $query->query( array( 'author' => 2 ) ) ) );
	assertSame( array( 2 ), postsQueryIds( $query->query( array( 'post_parent' => 1 ) ) ) );
	assertSame( array( 1 ), postsQueryIds( $query->query( array( 'name' => 'alpha' ) ) ) );
	assertSame( array( 3 ), postsQueryIds( $query->query( array( 'p' => 3, 'post_type' => 'page' ) ) ) );
	assertSame( array( 5, 1 ), postsQueryIds( $query->query( array( 'author' => array( 2, 4 ) ) ) ) );
} );

test( '字段过滤：包含排除、空数组与搜索通配符转义', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();

	assertSame( array( 4, 1 ), postsQueryIds( $query->query( array( 'post__in' => array( 1, 3, 4 ), 'post_status' => array( 'publish', 'draft' ) ) ) ) );
	assertSame( array( 5, 2 ), postsQueryIds( $query->query( array( 'post__not_in' => array( 1 ) ) ) ) );
	assertSame( array(), postsQueryIds( $query->query( array( 'post__in' => array() ) ) ) );
	assertSame( array( 1 ), postsQueryIds( $query->query( array( 'post_status' => 'publish', 's' => 'Alpha' ) ) ) );
	assertSame( array( 4 ), postsQueryIds( $query->query( array( 's' => 'Alpha', 'post_status' => 'draft' ) ) ) );
	assertSame( array( 5 ), postsQueryIds( $query->query( array( 's' => 'A_B%' ) ) ) );
} );

test( '排序与分页：完整表达式排序、paged、offset 与不限制条数', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();

	assertSame( array( 5, 2, 1 ), postsQueryIds( $query->query( array( 'orderby' => 'menu_order', 'order' => 'asc' ) ) ) );
	assertSame( array( 5, 2, 1 ), postsQueryIds( $query->query( array( 'orderby' => 'wp_posts.menu_order', 'order' => 'asc' ) ) ) );
	assertSame( array( 1, 2, 5 ), postsQueryIds( $query->query( array( 'order' => 'ASC' ) ) ) );
	assertSame( array( 2 ), postsQueryIds( $query->query( array( 'posts_per_page' => 1, 'paged' => 2, 'order' => 'ASC' ) ) ) );
	assertSame( array( 1, 2 ), postsQueryIds( $query->query( array( 'posts_per_page' => 2, 'offset' => 0, 'order' => 'ASC' ) ) ) );
	assertSame( array( 1, 2, 5 ), postsQueryIds( $query->query( array( 'posts_per_page' => -1, 'order' => 'ASC' ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'order' => 'sideways' ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'posts_per_page' => 0 ) ) );
} );

test( 'PostsQuery：输出列收窄，不含敏感字段', static function (): void {
	$wpdb = postsQueryFixture();
	$rows = ( new PostsQuery() )->query( array( 'p' => 1 ) );

	assertSame( array( 1 ), postsQueryIds( $rows ) );
	assertFalse( array_key_exists( 'post_password', $rows[0] ) );
	assertFalse( array_key_exists( 'post_content_filtered', $rows[0] ) );
	assertFalse( array_key_exists( 'to_ping', $rows[0] ) );
	assertFalse( array_key_exists( 'pinged', $rows[0] ) );
	assertSame( 'Alpha', $rows[0]['post_title'] );
	assertSame( 'secret_hash', $wpdb->medoo()->get( 'posts', 'post_password', array( 'ID' => 1 ) ) );
} );

test( '输出列：omit_content 只去掉正文，两步查询与 -1 分支都生效', static function (): void {
	postsQueryFixture();

	$full = ( new PostsQuery() )->query( array( 'p' => 1 ) );
	assertTrue( array_key_exists( 'post_content', $full[0] ), '默认仍取正文' );

	$sql     = '';
	$capture = static function ( string $captured ) use ( &$sql ): string {
		$sql = $captured;

		return $captured;
	};
	add_filter( 'wkr_posts_request', $capture );

	try {
		$slim = ( new PostsQuery() )->query( array( 'p' => 1, 'omit_content' => true ) );
	} finally {
		remove_filter( 'wkr_posts_request', $capture );
	}

	assertSame( array( 1 ), postsQueryIds( $slim ) );
	assertFalse( array_key_exists( 'post_content', $slim[0] ) );
	assertSame( 'Alpha', $slim[0]['post_title'] );
	assertFalse( str_contains( $sql, 'post_content' ), $sql );

	$all = ( new PostsQuery() )->query( array( 'posts_per_page' => -1, 'omit_content' => true ) );
	assertFalse( array_key_exists( 'post_content', $all[0] ), '-1 分支同样生效' );
} );

test( '参数规整：先归一再过 pre_query，钩子收到规整后的参数', static function (): void {
	postsQueryFixture();

	$seenByPre = null;
	$pre       = static function ( array $args ) use ( &$seenByPre ): array {
		$seenByPre = $args['omit_content'];

		return array_merge( $args, array( 'omit_content' => true ) );
	};
	$seen      = null;
	$results   = static function ( array $rows, array $args ) use ( &$seen ): array {
		$seen = $args;

		return $rows;
	};

	add_filter( 'wkr_posts_pre_query', $pre );
	add_filter( 'wkr_posts_results', $results, 10, 2 );

	try {
		$rows = ( new PostsQuery() )->query( array( 'p' => 1, 'omit_content' => 'true' ) );
	} finally {
		remove_filter( 'wkr_posts_pre_query', $pre );
		remove_filter( 'wkr_posts_results', $results, 10 );
	}

	assertSame( true, $seenByPre, 'pre_query 看到的是 parseArgs 归一后的布尔值' );
	assertFalse( array_key_exists( 'post_content', $rows[0] ), '钩子写入的布尔开关已生效' );
	assertSame( true, $seen['omit_content'], 'results 钩子收到最终参数' );

	$rows = ( new PostsQuery() )->query( array( 'p' => 1, 'omit_content' => 'false' ) );
	assertTrue( array_key_exists( 'post_content', $rows[0] ), '字符串 false 不开启' );
} );

test( 'SQL 钩子：子句过滤与最终语句过滤都生效', static function (): void {
	$wpdb  = postsQueryFixture();
	$query = new PostsQuery();

	$clauses = static function ( array $parts, array $args ): array {
		if ( isset( $args['language'] ) ) {
			$parts['where'] .= ' AND post_title = ' . $GLOBALS['wpdb']->prepare( '%s', $args['language'] );
		}

		return $parts;
	};
	$request = static fn ( string $sql, array $args ): string => $sql . ' /* captured */';

	add_filter( 'wkr_posts_clauses', $clauses, 10, 2 );
	add_filter( 'wkr_posts_request', $request, 10, 2 );

	try {
		assertSame( array( 2 ), postsQueryIds( $query->query( array( 'language' => 'Beta' ) ) ) );
		assertTrue( str_contains( implode( "\n", array_column( $wpdb->queries, 0 ) ), '/* captured */' ) );
	} finally {
		remove_filter( 'wkr_posts_clauses', $clauses, 10 );
		remove_filter( 'wkr_posts_request', $request, 10 );
	}

	assertSame( array( 5, 2, 1 ), postsQueryIds( $query->query() ) );
} );

test( '前置参数钩子：改写参数后下游钩子与预取都收到最终参数', static function (): void {
	$wpdb  = postsQueryFixture();
	$query = new PostsQuery();
	$seen  = array();
	$pre   = static function ( array $args ) use ( &$seen ): array {
		$seen[] = $args;

		$args['post_type']              = 'page';
		$args['update_post_meta_cache'] = false;
		$args['update_post_term_cache'] = false;
		$args['cache_thumbnails']       = false;
		$args['cache_views']            = false;

		return $args;
	};
	$results = static function ( array $rows, array $args ) use ( &$seen ): array {
		$seen[] = $args;

		return $rows;
	};

	add_filter( 'wkr_posts_pre_query', $pre );
	add_filter( 'wkr_posts_results', $results, 10, 2 );

	try {
		$before = $wpdb->medoo()->queryCount();
		$rows   = $query->query( array( 'order' => 'ASC' ) );
		$sqls   = $wpdb->medoo()->queryCount() - $before;
	} finally {
		remove_filter( 'wkr_posts_pre_query', $pre );
		remove_filter( 'wkr_posts_results', $results, 10 );
	}

	assertSame( array( 3 ), postsQueryIds( $rows ) );
	assertSame( 2, count( $seen ), '前置钩子与结果钩子各触发一次' );
	assertSame( 'post', $seen[0]['post_type'], '钩子收到的是合并默认值后的参数' );
	assertSame( 'page', $seen[1]['post_type'] );
	assertFalse( $seen[1]['update_post_meta_cache'] );
	assertFalse( $seen[1]['update_post_term_cache'] );
	assertFalse( $seen[1]['cache_thumbnails'] );
	assertFalse( $seen[1]['cache_views'] );
	assertSame( 2, $sqls, '改写后的开关跳过预取，只剩取 ID 与回表两条 SQL' );
} );

test( '前置参数钩子：空 ID 分支只触发一次，返回值非数组时抛参数异常', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();
	$count = 0;
	$pre   = static function ( array $args ) use ( &$count ): array {
		++$count;

		return $args;
	};

	add_filter( 'wkr_posts_pre_query', $pre );

	try {
		assertSame( array(), $query->query( array( 'post__in' => array() ) ) );
		assertSame( 1, $count );
	} finally {
		remove_filter( 'wkr_posts_pre_query', $pre );
	}

	$bad = static fn (): string => 'bad';
	add_filter( 'wkr_posts_pre_query', $bad );

	try {
		assertThrows( InvalidArgumentException::class, static fn () => $query->query() );
	} finally {
		remove_filter( 'wkr_posts_pre_query', $bad );
	}
} );

test( '两步查询：先取 ID 再按主键回表，并保持顺序', static function (): void {
	$wpdb  = postsQueryFixture();
	$query = new PostsQuery();

	$rows = $query->query( array( 'orderby' => 'menu_order', 'order' => 'ASC' ) );
	$sqls = array_column( $wpdb->queries, 0 );
	$idSql = array_values( array_filter(
		$sqls,
		static fn ( string $sql ): bool => str_starts_with( $sql, 'SELECT wp_posts.ID FROM wp_posts' )
	) );
	$rowSql = array_values( array_filter(
		$sqls,
		static fn ( string $sql ): bool => str_contains( $sql, 'wp_posts.ID IN (' )
	) );

	assertSame( array( 5, 2, 1 ), postsQueryIds( $rows ) );
	assertSame( 1, count( $idSql ) );
	assertSame( 1, count( $rowSql ) );
	assertTrue( str_contains( $rowSql[0], 'LIMIT 3' ), $rowSql[0] );
	assertFalse( str_contains( $rowSql[0], 'OFFSET' ), $rowSql[0] );
} );

test( '两步查询：posts_per_page=-1 跳过拆分', static function (): void {
	$wpdb = postsQueryFixture();

	( new PostsQuery() )->query( array( 'posts_per_page' => -1 ) );

	$sqls  = array_column( $wpdb->queries, 0 );
	$idSql = array_filter(
		$sqls,
		static fn ( string $sql ): bool => str_starts_with( $sql, 'SELECT wp_posts.ID FROM wp_posts' )
	);

	assertSame( array(), $idSql );
} );

test( '两步查询：request 与 results 仍各触发一次', static function (): void {
	postsQueryFixture();
	$requestCount = 0;
	$resultsCount = 0;
	$request      = static function ( string $sql ) use ( &$requestCount ): string {
		++$requestCount;

		return $sql;
	};
	$results      = static function ( array $rows ) use ( &$resultsCount ): array {
		++$resultsCount;

		return $rows;
	};

	add_filter( 'wkr_posts_request', $request );
	add_filter( 'wkr_posts_results', $results );

	try {
		( new PostsQuery() )->query();
	} finally {
		remove_filter( 'wkr_posts_request', $request );
		remove_filter( 'wkr_posts_results', $results );
	}

	assertSame( 1, $requestCount );
	assertSame( 1, $resultsCount );
} );

test( '两步查询：空 ID 分支仍由基类触发一次 results，且不回表', static function (): void {
	$wpdb         = postsQueryFixture();
	$resultsCount = 0;
	$results      = static function ( array $rows ) use ( &$resultsCount ): array {
		++$resultsCount;

		return $rows;
	};

	add_filter( 'wkr_posts_results', $results );

	try {
		$rows = ( new PostsQuery() )->query( array( 'post__in' => array() ) );
	} finally {
		remove_filter( 'wkr_posts_results', $results );
	}

	assertSame( array(), $rows );
	assertSame( 1, $resultsCount );

	$rowSql = array_filter(
		array_column( $wpdb->queries, 0 ),
		static fn ( string $sql ): bool => str_contains( $sql, 'wp_posts.ID IN (' )
	);
	assertSame( array(), $rowSql );
} );

test( '结果钩子：接收结果行与缓存参数并可改写返回值', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();

	$seen    = array();
	$results = static function ( array $rows, array $args ) use ( &$seen ): array {
		$seen[] = array( $rows, $args );

		return array_slice( $rows, 0, 1 );
	};

	add_filter( 'wkr_posts_results', $results, 10, 2 );

	try {
		$rows = $query->query( array( 'post_type' => 'post' ) );
		$query->query( array(
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );
	} finally {
		remove_filter( 'wkr_posts_results', $results, 10 );
	}

	assertSame( 1, count( $rows ), '结果钩子返回值应成为最终查询结果' );
	assertSame( 5, (int) $rows[0]['ID'] );
	assertSame( 2, count( $seen ) );
	assertSame( array( 5, 2, 1 ), array_map( 'intval', array_column( $seen[0][0], 'ID' ) ) );
	assertTrue( $seen[0][1]['update_post_meta_cache'] );
	assertTrue( $seen[0][1]['update_post_term_cache'] );
	assertFalse( $seen[1][1]['update_post_meta_cache'] );
	assertFalse( $seen[1][1]['update_post_term_cache'] );
} );

test( '批量预取：posts + meta + term 各一条 SQL，后续逐条读取不再查库', static function (): void {
	$allow = static fn (): array => array( 'color', 'price' );
	add_filter( 'wkr_posts_public_meta', $allow );

	try {
		$wpdb   = postsQueryFixture();
		$query  = new PostsQuery();
		$loader = new PostDataLoader();

		$before = $wpdb->medoo()->queryCount();
		$rows   = $query->query( array( 'posts_per_page' => -1, 'order' => 'ASC', 'cache_thumbnails' => false, 'cache_views' => false ) );
		$after  = $wpdb->medoo()->queryCount();

		assertSame( array( 1, 2, 5 ), postsQueryIds( $rows ) );
		assertSame( 3, $after - $before, 'posts、meta、term 各一条 SQL' );

		$news     = array( 'term_id' => 10, 'name' => 'News', 'slug' => 'news' );
		$featured = array( 'term_id' => 11, 'name' => 'Featured', 'slug' => 'featured' );
		$reads    = $wpdb->medoo()->queryCount();
		$attached = $loader->attach( $rows );

		assertSame( array( 'color' => array( 'blue' ), 'price' => array( '10' ) ), $attached[0]['meta'] );
		assertSame( array( 'color' => array( 'red' ), 'price' => array( '20' ) ), $attached[1]['meta'] );
		assertSame( array(), $attached[2]['meta'], 'post 5 无 meta' );
		assertSame( array( $news, $featured ), $loader->getTerms( 1, 'category' ) );
		assertSame( array( $featured ), $loader->getTerms( 2, 'category' ) );
		assertSame( array(), $loader->getTerms( 5, 'category' ) );
		assertSame( array( 'category' => array( $news, $featured ) ), $loader->getTerms( 1 ) );
		assertSame( $reads, $wpdb->medoo()->queryCount(), '预取命中后不再查库' );
	} finally {
		remove_filter( 'wkr_posts_public_meta', $allow );
	}
} );

test( '预取开关：关闭后不额外查询，读取按 post 单查回填', static function (): void {
	$allow = static fn (): array => array( 'color' );
	add_filter( 'wkr_posts_public_meta', $allow );

	try {
		$wpdb   = postsQueryFixture();
		$query  = new PostsQuery();
		$loader = new PostDataLoader();

		$before = $wpdb->medoo()->queryCount();
		$query->query( array( 'posts_per_page' => -1, 'order' => 'ASC', 'update_post_meta_cache' => false, 'update_post_term_cache' => false, 'cache_thumbnails' => false, 'cache_views' => false ) );
		assertSame( $before + 1, $wpdb->medoo()->queryCount(), '两开关关闭时只查 posts' );

		$attached = $loader->attach( array( array( 'ID' => 1 ) ) );
		assertSame( $before + 3, $wpdb->medoo()->queryCount(), 'meta、term 各单查一次' );
		assertSame( array( 'color' => array( 'blue' ) ), $attached[0]['meta'] );
		assertSame( array(
			array( 'term_id' => 10, 'name' => 'News', 'slug' => 'news' ),
			array( 'term_id' => 11, 'name' => 'Featured', 'slug' => 'featured' ),
		), $attached[0]['terms']['category'] );
	} finally {
		remove_filter( 'wkr_posts_public_meta', $allow );
	}
} );

test( '预取基于结果钩子改写后的行', static function (): void {
	$allow = static fn (): array => array( 'color' );
	add_filter( 'wkr_posts_public_meta', $allow );

	try {
		$wpdb   = postsQueryFixture();
		$query  = new PostsQuery();
		$loader = new PostDataLoader();

		$onlySecond = static fn ( array $rows ): array => array_slice( $rows, 1, 1 );
		add_filter( 'wkr_posts_results', $onlySecond, 10, 1 );

		try {
			$rows = $query->query( array( 'posts_per_page' => -1, 'order' => 'ASC' ) );
		} finally {
			remove_filter( 'wkr_posts_results', $onlySecond, 10 );
		}

		assertSame( array( 2 ), postsQueryIds( $rows ) );
		$before   = $wpdb->medoo()->queryCount();
		$attached = $loader->attach( $rows );
		assertSame( array( 'color' => array( 'red' ) ), $attached[0]['meta'] );
		assertSame( $before, $wpdb->medoo()->queryCount(), '只有改写后的行被预取' );
	} finally {
		remove_filter( 'wkr_posts_public_meta', $allow );
	}
} );

test( 'tax_query：IN / NOT IN / AND 与 relation 组合', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();

	$news = array( array( 'taxonomy' => 'category', 'field' => 'term_id', 'terms' => array( 10 ) ) );

	assertSame( array( 1 ), postsQueryIds( $query->query( array( 'tax_query' => $news ) ) ) );
	assertSame( array( 5, 2 ), postsQueryIds( $query->query( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array( 10 ), 'operator' => 'NOT IN' ) ) ) ) ) );
	assertSame(
		array( 1 ),
		postsQueryIds( $query->query( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array( 10, 11 ), 'operator' => 'AND' ) ) ) ) )
	);
	assertSame(
		array( 1 ),
		postsQueryIds( $query->query( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array( 10, 11 ), 'operator' => 'AND' ), array( 'taxonomy' => 'post_tag', 'terms' => array( 12 ), 'operator' => 'NOT IN' ) ) ) ) )
	);
	assertSame(
		array( 5, 2, 1 ),
		postsQueryIds( $query->query( array( 'tax_query' => array( 'relation' => 'OR', $news[0], array( 'taxonomy' => 'post_tag', 'terms' => array( 12 ), 'operator' => 'NOT IN' ) ) ) ) )
	);
	assertSame( array(), postsQueryIds( $query->query( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array() ) ) ) ) ) );
} );

test( 'tax_query：slug / term_taxonomy_id / EXISTS / NOT EXISTS', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();

	assertSame( array( 1 ), postsQueryIds( $query->query( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => array( 'news' ) ) ) ) ) ) );
	assertSame( array( 1 ), postsQueryIds( $query->query( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'field' => 'term_taxonomy_id', 'terms' => array( 100 ) ) ) ) ) ) );
	assertSame( array( 2, 1 ), postsQueryIds( $query->query( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'operator' => 'EXISTS' ) ) ) ) ) );
	assertSame( array( 5 ), postsQueryIds( $query->query( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'operator' => 'NOT EXISTS' ) ) ) ) ) );
} );

test( 'tax_query：IN 走 term_taxonomy_id 索引与 GROUP BY', static function (): void {
	postsQueryFixture();
	$sql     = '';
	$capture = static function ( string $captured ) use ( &$sql ): string {
		$sql = $captured;

		return $captured;
	};

	add_filter( 'wkr_posts_request', $capture );

	try {
		$rows = ( new PostsQuery() )->query( array(
			'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array( 10 ) ) ),
		) );
	} finally {
		remove_filter( 'wkr_posts_request', $capture );
	}

	assertSame( array( 1 ), postsQueryIds( $rows ) );
	assertTrue( str_contains( $sql, 'LEFT JOIN wp_term_relationships ON wp_posts.ID = wp_term_relationships.object_id' ), $sql );
	assertTrue( str_contains( $sql, 'wp_term_relationships.term_taxonomy_id IN (100)' ), $sql );
	assertTrue( str_contains( $sql, 'GROUP BY wp_posts.ID' ), $sql );
	assertFalse( str_contains( $sql, 'EXISTS' ), $sql );
} );

test( 'tax_query：多个 IN 条款使用不同别名', static function (): void {
	postsQueryFixture();
	$sql     = '';
	$capture = static function ( string $captured ) use ( &$sql ): string {
		$sql = $captured;

		return $captured;
	};

	add_filter( 'wkr_posts_request', $capture );

	try {
		$rows = ( new PostsQuery() )->query( array(
			'tax_query' => array(
				array( 'taxonomy' => 'category', 'terms' => array( 10 ) ),
				array( 'taxonomy' => 'category', 'terms' => array( 11 ) ),
			),
		) );
	} finally {
		remove_filter( 'wkr_posts_request', $capture );
	}

	assertSame( array( 1 ), postsQueryIds( $rows ) );
	assertTrue( str_contains( $sql, 'LEFT JOIN wp_term_relationships AS tt1 ON wp_posts.ID = tt1.object_id' ), $sql );
	assertTrue( str_contains( $sql, 'tt1.term_taxonomy_id IN (101)' ), $sql );
} );

test( 'tax_query：非法参数抛异常', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();

	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'tax_query' => array( 'relation' => 'XOR' ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'field' => 'bad' ) ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'operator' => 'LIKE' ) ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'tax_query' => array( array( 'taxonomy' => '' ) ) ) ) );
} );

test( 'meta_query：等值、IN、数值比较、LIKE 与存在性', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();

	assertSame( array( 1 ), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'color', 'value' => 'blue' ) ) ) ) ) );
	assertSame( array( 2, 1 ), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'color', 'value' => array( 'blue', 'red' ), 'compare' => 'IN' ) ) ) ) ) );
	assertSame( array( 5, 1 ), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'color', 'value' => array( 'red' ), 'compare' => 'NOT IN' ) ) ) ) ) );
	assertSame( array( 2 ), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'price', 'value' => 15, 'compare' => '>', 'type' => 'NUMERIC' ) ) ) ) ) );
	assertSame( array(), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'price', 'value' => 100, 'compare' => '>', 'type' => 'NUMERIC' ) ) ) ) ) );
	assertSame( array( 1 ), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'price', 'value' => 10.5, 'compare' => '<', 'type' => 'NUMERIC' ) ) ) ) ) );
	assertSame( array( 2 ), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'price', 'value' => array( '10.5', '20' ), 'compare' => 'IN', 'type' => 'NUMERIC' ) ) ) ) ) );
	assertSame( array( 1 ), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'color', 'value' => 'bl', 'compare' => 'LIKE' ) ) ) ) ) );
	assertSame( array( 2 ), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'color', 'value' => 'bl', 'compare' => 'NOT LIKE' ) ) ) ) ) );

	// MySQL 反斜杠需双写，ESCAPE 值必须经 PDO quote，不能写死 SQL 字面量。
	$mysql = new class( 'sqlite::memory:' ) extends PDO {
		#[\Override]
		public function quote( string $string, int $type = PDO::PARAM_STR ): string|false {
			return "'" . str_replace( '\\', '\\\\', $string ) . "'";
		}
	};
	$wpdb            = $GLOBALS['wpdb'];
	$original        = $wpdb->medoo()->pdo;
	$wpdb->medoo()->pdo = $mysql;

	try {
		$field = new PostsFieldQuery( $wpdb );
		assertTrue( str_contains( $field->build( array( 's' => 'Alpha' ) )[0], "ESCAPE '\\\\'" ) );

		$meta = new MetaQuery( $wpdb, new QueryBindings( array(
			'table'        => 'wp_posts',
			'primaryKey'   => 'ID',
			'metaTable'    => 'wp_postmeta',
			'foreignKey'   => 'post_id',
			'orderColumns' => array( 'post_date' ),
			'dateColumns'  => array( 'post_date' ),
		) ) );
		$condition = $meta->build( array( array( 'key' => 'color', 'value' => 'bl', 'compare' => 'LIKE' ) ) );
		assertTrue( str_contains( (string) $condition, "ESCAPE '\\\\'" ) );
	} finally {
		$wpdb->medoo()->pdo = $original;
	}
	assertSame( array( 2, 1 ), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'color', 'compare' => 'EXISTS' ) ) ) ) ) );
	assertSame( array( 5 ), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'color', 'compare' => 'NOT EXISTS' ) ) ) ) ) );
	assertSame(
		array( 2, 1 ),
		postsQueryIds( $query->query( array( 'meta_query' => array( 'relation' => 'OR', array( 'key' => 'color', 'value' => 'red' ), array( 'key' => 'price', 'value' => 10, 'type' => 'NUMERIC' ) ) ) ) )
	);
	assertSame( array(), postsQueryIds( $query->query( array( 'meta_query' => array( array( 'key' => 'color', 'value' => array(), 'compare' => 'IN' ) ) ) ) ) );
} );

test( 'date_query：日期部件、边界、column 与 relation', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();

	assertSame( array( 5 ), postsQueryIds( $query->query( array( 'date_query' => array( array( 'after' => '2026-01-03 00:00:00' ) ) ) ) ) );
	assertSame( array( 2, 1 ), postsQueryIds( $query->query( array( 'date_query' => array( array( 'before' => '2026-01-02 00:00:00' ) ) ) ) ) );
	assertSame( array( 1 ), postsQueryIds( $query->query( array( 'date_query' => array( array( 'before' => '2026-01-02 00:00:00', 'inclusive' => false ) ) ) ) ) );
	assertSame( array( 2 ), postsQueryIds( $query->query( array( 'date_query' => array( array( 'year' => 2026, 'month' => 1, 'day' => 2 ) ) ) ) ) );
	assertSame( array( 5, 2, 1 ), postsQueryIds( $query->query( array( 'date_query' => array( array( 'year' => 2026, 'month' => 1 ) ) ) ) ) );
	assertSame( array( 5, 1 ), postsQueryIds( $query->query( array( 'date_query' => array( 'relation' => 'OR', array( 'year' => 2026, 'month' => 1, 'day' => 1 ), array( 'year' => 2026, 'month' => 1, 'day' => 5 ) ) ) ) ) );
	assertSame( array( 5, 2, 1 ), postsQueryIds( $query->query( array( 'date_query' => array( array( 'column' => 'post_modified', 'after' => '2026-06-01 00:00:00' ) ) ) ) ) );
	assertSame( array(), postsQueryIds( $query->query( array( 'date_query' => array( array( 'after' => '2026-06-01 00:00:00' ) ) ) ) ) );
	assertSame(
		array( 2 ),
		postsQueryIds( $query->query( array(
			'meta_query' => array( array( 'key' => 'color', 'value' => 'red' ) ),
			'tax_query'  => array( array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => array( 'featured' ) ) ),
			'date_query' => array( array( 'year' => 2026, 'month' => 1, 'day' => 2 ) ),
		) ) )
	);
} );

test( 'meta_query / date_query：非法参数抛异常', static function (): void {
	postsQueryFixture();
	$query = new PostsQuery();

	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'meta_query' => array( 'relation' => 'XOR' ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'meta_query' => array( array( 'key' => 'color', 'compare' => 'REGEXP' ) ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'meta_query' => array( array( 'key' => 'color', 'type' => 'BINARY' ) ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'meta_query' => array( array( 'compare' => 'EXISTS' ) ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'date_query' => array( 'relation' => 'XOR' ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'date_query' => array( array( 'column' => 'post_title' ) ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'date_query' => array( array( 'month' => 1 ) ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $query->query( array( 'date_query' => array( array() ) ) ) );
} );

test( '查询前置条件缺失抛 LogicException', static function (): void {
	postsQueryFixture();
	$wpdb = $GLOBALS['wpdb'];
	unset( $GLOBALS['wpdb'] );

	try {
		assertThrows( LogicException::class, static fn () => new PostsQuery() );
	} finally {
		$GLOBALS['wpdb'] = $wpdb;
	}
} );

test( '绑定传参：同一套条件类可用于 users 表', static function (): void {
	$wpdb = postsQueryFixture();

	$bindings = new QueryBindings( array(
		'table'        => $wpdb->users,
		'primaryKey'   => 'ID',
		'metaTable'    => $wpdb->usermeta,
		'foreignKey'   => 'user_id',
		'orderColumns' => array( 'user_login', 'ID', 'user_registered' ),
		'dateColumns'  => array( 'user_registered' ),
	) );

	$meta  = new MetaQuery( $wpdb, $bindings );
	$order = new OrderQuery( $bindings );
	$date  = new DateQuery( $wpdb, $bindings );

	$metaWhere = $meta->build( array( array( 'key' => 'locale', 'value' => 'zh_CN' ) ) );
	$dateWhere = $date->build( array( array( 'after' => '2026-01-15 00:00:00' ) ) );
	$orderBy   = $order->build( array( 'orderby' => 'user_login', 'order' => 'ASC' ) );

	assertTrue( str_contains( $metaWhere, 'pm.user_id = wp_users.ID' ) );
	assertTrue( str_contains( $dateWhere, 'wp_users.user_registered >=' ) );

	$sql = 'SELECT ' . $wpdb->users . '.ID FROM ' . $wpdb->users
		. ' WHERE ' . $metaWhere . ' AND ' . $dateWhere . ' ORDER BY ' . $orderBy;

	assertSame( array( 7, 8 ), array_map( 'intval', array_column( $wpdb->get_results( $sql, ARRAY_A ), 'ID' ) ) );
	assertSame( 'pa.total_views ASC', $order->build( array( 'orderby' => 'pa.total_views', 'order' => 'ASC' ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $date->build( array( array( 'column' => 'post_date', 'year' => 2026 ) ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => new QueryBindings( array() ) );
} );

test( '底层排序信任调用方：带限定的表达式原样用，裸字段补表名前缀', static function (): void {
	$wpdb = postsQueryFixture();

	$bindings = new QueryBindings( array(
		'table'        => $wpdb->posts,
		'primaryKey'   => 'ID',
		'metaTable'    => $wpdb->postmeta,
		'foreignKey'   => 'post_id',
		'orderColumns' => array( 'post_date', 'ID' ),
		'dateColumns'  => array( 'post_date' ),
	) );
	$order = new OrderQuery( $bindings );

	// 底层不校验字段是否属于本表：内部调用方传完整表达式或任意字段都拼入 ORDER BY。
	assertSame( 'pa.total_views DESC', $order->build( array( 'orderby' => 'pa.total_views' ) ) );
	assertSame( 'pa.total_views ASC', $order->build( array( 'orderby' => 'pa.total_views', 'order' => 'asc' ) ) );
	assertSame( 'wp_posts.post_date DESC', $order->build( array() ) );
	assertSame( 'wp_posts.unknown_field DESC', $order->build( array( 'orderby' => 'unknown_field' ) ) );

	// 形态与方向校验仍在底层。
	assertThrows( InvalidArgumentException::class, static fn () => $order->build( array( 'orderby' => '' ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $order->build( array( 'orderby' => 42 ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => $order->build( array( 'order' => 'sideways' ) ) );
} );

test( '绑定传参：同一套条件类可用于 comments 表', static function (): void {
	$wpdb = postsQueryFixture();

	$bindings = new QueryBindings( array(
		'table'        => $wpdb->comments,
		'primaryKey'   => 'comment_ID',
		'metaTable'    => $wpdb->commentmeta,
		'foreignKey'   => 'comment_id',
		'orderColumns' => array( 'comment_date', 'comment_ID', 'comment_author' ),
		'dateColumns'  => array( 'comment_date' ),
	) );

	$meta  = new MetaQuery( $wpdb, $bindings );
	$order = new OrderQuery( $bindings );
	$date  = new DateQuery( $wpdb, $bindings );

	$metaWhere = $meta->build( array( array( 'key' => 'rating', 'value' => 5, 'type' => 'NUMERIC' ) ) );
	$dateWhere = $date->build( array( array( 'after' => '2026-05-02 00:00:00', 'inclusive' => false ) ) );
	$orderBy   = $order->build( array( 'orderby' => 'comment_date', 'order' => 'DESC' ) );

	assertTrue( str_contains( $metaWhere, 'pm.comment_id = wp_comments.comment_ID' ) );
	assertTrue( str_contains( $dateWhere, 'wp_comments.comment_date >' ) );

	$sql = 'SELECT ' . $wpdb->comments . '.comment_ID FROM ' . $wpdb->comments
		. ' WHERE ' . $metaWhere . ' AND ' . $dateWhere . ' ORDER BY ' . $orderBy;

	assertSame( array( 23 ), array_map( 'intval', array_column( $wpdb->get_results( $sql, ARRAY_A ), 'comment_ID' ) ) );
} );

test( 'AbstractQuery：另一份绑定直接复用分页、排序与四组钩子', static function (): void {
	$wpdb = postsQueryFixture();

	$query = new class extends AbstractQuery {
		/** @var array<string, mixed> */
		protected const DEFAULT_ARGS = array(
			'order'          => 'ASC',
			'posts_per_page' => 10,
			'paged'          => 1,
			'offset'         => null,
		);

		#[\Override]
		protected function makeBindings( Wpdb $wpdb ): QueryBindings {
			return new QueryBindings( array(
				'table'        => $wpdb->users,
				'primaryKey'   => 'ID',
				'metaTable'    => $wpdb->usermeta,
				'foreignKey'   => 'user_id',
				'orderColumns' => array( 'user_login', 'ID' ),
				'dateColumns'  => array( 'user_registered' ),
			) );
		}

		#[\Override]
		protected function hooks(): array {
			return array(
				'pre_query' => 'wkr_user_fixture_pre_query',
				'clauses'   => 'wkr_user_fixture_clauses',
				'request'   => 'wkr_user_fixture_request',
				'results'   => 'wkr_user_fixture_results',
			);
		}

		#[\Override]
		protected function where(): array {
			return $this->commonWhere();
		}
	};

	$ids = static fn ( array $rows ): array => array_map( 'intval', array_column( $rows, 'ID' ) );

	assertSame( array( 7, 8, 9 ), $ids( $query->query() ), '默认排序取绑定白名单首项' );
	assertSame( array( 9 ), $ids( $query->query( array( 'posts_per_page' => 2, 'paged' => 2 ) ) ) );
	assertSame(
		array( 7, 8 ),
		$ids( $query->query( array( 'meta_query' => array( array( 'key' => 'locale', 'value' => 'zh_CN' ) ) ) ) )
	);

	$clauses = static function ( array $parts, array $args ): array {
		$glue           = $parts['where'] === '' ? '' : ' AND ';
		$parts['where'] .= $glue . 'user_login = ' . $GLOBALS['wpdb']->prepare( '%s', $args['login'] );

		return $parts;
	};
	$request = static fn ( string $sql, array $args ): string => $sql . ' /* fixture */';

	add_filter( 'wkr_user_fixture_clauses', $clauses, 10, 2 );
	add_filter( 'wkr_user_fixture_request', $request, 10, 2 );

	try {
		assertSame( array( 9 ), $ids( $query->query( array( 'login' => 'carol' ) ) ) );
		assertTrue( str_contains( $wpdb->last_query, '/* fixture */' ) );
	} finally {
		remove_filter( 'wkr_user_fixture_clauses', $clauses, 10 );
		remove_filter( 'wkr_user_fixture_request', $request, 10 );
	}

	$pre = static fn ( array $args ): array => array_merge( $args, array( 'posts_per_page' => 2 ) );
	add_filter( 'wkr_user_fixture_pre_query', $pre );

	try {
		assertSame( array( 7, 8 ), $ids( $query->query() ) );
	} finally {
		remove_filter( 'wkr_user_fixture_pre_query', $pre );
	}
} );

test( '全局读取函数命中 PostsQuery 预热：浏览量与附件 URL 逐条读不再查库', static function (): void {
	$wpdb  = postsQueryFixture();
	$medoo = $wpdb->medoo();
	$medoo->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_attachments ( ID INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER, file_path TEXT, mime_type TEXT, meta_key TEXT, created_at INTEGER )' );
	$medoo->insert( 'wnd_attachments', array( 'ID' => 61, 'post_id' => 1, 'file_path' => '2026/12/20/cover.png', 'mime_type' => 'image/png' ) );
	$medoo->insert( 'postmeta', array( 'post_id' => 1, 'meta_key' => 'wnd_meta', 'meta_value' => serialize( array( '_thumbnail_id' => 61 ) ) ) );

	$query = new PostsQuery();
	$query->query( array( 'posts_per_page' => -1 ) );

	$before = $medoo->queryCount();
	assertSame( 10, wkr_get_views( 1 ), '命中 fixture 已有的统计行' );
	assertSame( $before, $medoo->queryCount(), '浏览量预热命中后不查库' );
	assertSame( '/2026/12/20/cover.png', wkr_get_attachment_url( 61 ) );
} );

test( '全局读取函数未预热时单查回填：浏览量缺行返回 0，附件 URL 走相对路径', static function (): void {
	$wpdb  = postsQueryFixture();
	$medoo = $wpdb->medoo();
	$medoo->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_attachments ( ID INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER, file_path TEXT, mime_type TEXT, meta_key TEXT, created_at INTEGER )' );
	$medoo->insert( 'wnd_attachments', array( 'ID' => 61, 'post_id' => 1, 'file_path' => '2026/12/20/cover.png', 'mime_type' => 'image/png' ) );

	// 不经 PostsQuery 预热，直接读：首次各查一次，之后命中。
	assertSame( 0, wkr_get_views( 999 ), '统计缺行返回 0' );
	assertSame( '/2026/12/20/cover.png', wkr_get_attachment_url( 61 ) );

	$before = $medoo->queryCount();
	assertSame( 0, wkr_get_views( 999 ) );
	assertSame( '/2026/12/20/cover.png', wkr_get_attachment_url( 61 ) );
	assertSame( $before, $medoo->queryCount(), '回填后逐条读不再查库' );
} );
