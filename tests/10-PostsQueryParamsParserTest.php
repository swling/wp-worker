<?php
declare( strict_types=1 );

use App\Config;
use App\DB\Database;
use App\Http\Request;
use App\Router;
use App\Api\Query\PostsQueryParamsParser;

/**
 * 执行 Posts 接口并取回响应信封；Redis 关闭以绕过 QueryCache。
 *
 * @param array<string, mixed> $query 查询串参数
 * @return array<string, mixed> 解码后的响应
 */
function postsApiResponse( array $query ): array {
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
	$_SERVER['REQUEST_URI']    = '/api/query/posts';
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

test( 'PostsQueryParamsParser：短别名与布尔字符串', static function (): void {
	assertSame(
		array(
			'post_type'              => 'page',
			'post_status'            => 'publish',
			's'                      => 'Alpha',
			'paged'                  => 2,
			'posts_per_page'         => 5,
			'update_post_term_cache' => false,
			'order'                  => 'DESC',
		),
		PostsQueryParamsParser::parse( array(
			'type'                   => 'page',
			'status'                 => 'publish',
			'search'                 => 'Alpha',
			'pages'                  => '2',
			'number'                 => '5',
			'update_post_term_cache' => 'false',
		) )
	);
} );

test( 'PostsQueryParamsParser：_meta_ / _term_ / _post_ 前缀', static function (): void {
	$args = PostsQueryParamsParser::parse( array(
		'_meta_color'    => 'blue',
		'_meta_price'    => 'exists',
		'_meta_extra'    => 'not_exists',
		'_term_category' => 'news',
		'_term_brand'    => '10',
		'_post_author'   => '2',
		'_post_post__in' => '1,2,3',
		'_post_unknown'  => 'ignored',
	) );

	assertSame( array( 'key' => 'color', 'value' => 'blue', 'compare' => '=' ), $args['meta_query'][0] );
	assertSame( array( 'key' => 'price', 'compare' => 'EXISTS' ), $args['meta_query'][1] );
	assertSame( array( 'key' => 'extra', 'compare' => 'NOT EXISTS' ), $args['meta_query'][2] );
	assertSame( array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => 'news' ), $args['tax_query'][0] );
	assertSame( array( 'taxonomy' => 'brand', 'field' => 'term_id', 'terms' => '10' ), $args['tax_query'][1] );
	assertSame( '2', $args['author'] );
	assertSame( array( 1, 2, 3 ), $args['post__in'] );
	assertFalse( array_key_exists( 'unknown', $args ) );
} );

test( 'PostsQueryParamsParser：白名单与 JSON 结构化参数', static function (): void {
	$metaQuery  = array( array( 'key' => 'price', 'value' => 10.5, 'compare' => '>', 'type' => 'NUMERIC' ) );
	$taxQuery   = array( 'relation' => 'OR', array( 'taxonomy' => 'category', 'terms' => array( 10 ) ) );
	$dateQuery  = array( array( 'year' => 2026, 'month' => 1 ) );
	$extra      = 'ignored';

	$args = PostsQueryParamsParser::parse( array(
		'meta_query'    => json_encode( $metaQuery ),
		'tax_query'     => json_encode( $taxQuery ),
		'date_query'    => json_encode( $dateQuery ),
		'orderby'       => 'menu_order',
		'post__not_in'  => '4,5',
		'unknown_param' => $extra,
	) );

	assertSame( $metaQuery, $args['meta_query'] );
	assertSame( $taxQuery, $args['tax_query'] );
	assertSame( $dateQuery, $args['date_query'] );
	assertSame( 'menu_order', $args['orderby'] );
	assertSame( array( 4, 5 ), $args['post__not_in'] );
	assertFalse( array_key_exists( 'unknown_param', $args ) );
} );

test( 'PostsQueryParamsParser：搜索词 false 不被当成布尔开关', static function (): void {
	$allow = static fn (): array => array( 'color', 'price' );
	add_filter( 'wkr_posts_public_meta', $allow );

	try {
		postsQueryFixture();

		$false = postsApiResponse( array( 'search' => 'false' ) );
		assertSame( 200, $false['status'] );
		assertSame( array(), $false['data']['items'] );

		$cacheOff = postsApiResponse( array( 'post__in' => '1', 'update_post_meta_cache' => 'false' ) );
		assertSame( array( 'color' => array( 'blue' ), 'price' => array( '10' ) ), $cacheOff['data']['items'][0]['meta'] );
	} finally {
		remove_filter( 'wkr_posts_public_meta', $allow );
	}
} );

test( 'PostsQueryParamsParser：status 默认仅 publish，filter 可放行其他状态', static function (): void {
	assertSame( 'publish', PostsQueryParamsParser::parse( array() )['post_status'] );
	assertThrows( InvalidArgumentException::class, static fn () => PostsQueryParamsParser::parse( array( 'status' => 'draft' ) ) );

	$allow = static fn ( array $statuses ): array => array( ...$statuses, 'draft' );
	add_filter( 'wkr_posts_public_statuses', $allow );

	try {
		assertSame( 'draft', PostsQueryParamsParser::parse( array( 'status' => 'draft' ) )['post_status'] );
	} finally {
		remove_filter( 'wkr_posts_public_statuses', $allow );
	}

	assertThrows( InvalidArgumentException::class, static fn () => PostsQueryParamsParser::parse( array( 'status' => 'draft' ) ) );
} );

test( 'PostsQueryParamsParser：非法值抛异常', static function (): void {
	assertThrows( InvalidArgumentException::class, static fn () => PostsQueryParamsParser::parse( array( 'meta_query' => 'not json' ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => PostsQueryParamsParser::parse( array( 'post__in' => '1,a' ) ) );
	assertThrows( InvalidArgumentException::class, static fn () => PostsQueryParamsParser::parse( array( 'date_query' => 123 ) ) );
} );

test( 'Posts 接口：基础列表与分页 has_more', static function (): void {
	postsQueryFixture();

	$first  = postsApiResponse( array( 'per_page' => '2', 'page' => '1' ) );
	$second = postsApiResponse( array( 'per_page' => '2', 'page' => '2' ) );

	assertSame( 200, $first['status'] );
	assertSame( array( 5, 2 ), array_column( $first['data']['items'], 'ID' ) );
	assertTrue( $first['data']['has_more'] );
	assertSame( 1, $first['data']['page'] );
	assertSame( 2, $first['data']['per_page'] );
	assertSame( array( 1 ), array_column( $second['data']['items'], 'ID' ) );
	assertFalse( $second['data']['has_more'] );
} );

test( 'Posts 接口：别名、搜索与 meta/tax 组合查询', static function (): void {
	postsQueryFixture();

	$search = postsApiResponse( array( 'search' => 'Alpha' ) );
	assertSame( array( 1 ), array_column( $search['data']['items'], 'ID' ) );

	$combined = postsApiResponse( array( '_meta_color' => 'blue', '_term_category' => 'news' ) );
	assertSame( array( 1 ), array_column( $combined['data']['items'], 'ID' ) );

	$json = postsApiResponse( array(
		'tax_query'  => json_encode( array( array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => array( 'featured' ) ) ) ),
		'date_query' => json_encode( array( array( 'after' => '2026-01-02 00:00:00' ) ) ),
	) );
	assertSame( array( 2 ), array_column( $json['data']['items'], 'ID' ) );
} );

test( 'Posts 接口：非法参数返回 400', static function (): void {
	postsQueryFixture();

	$badQuery = postsApiResponse( array( 'meta_query' => 'not json' ) );
	assertSame( 400, $badQuery['status'] );
	assertSame( 'invalid_query', $badQuery['error']['code'] );

	$badStatus = postsApiResponse( array( 'status' => 'unknown' ) );
	assertSame( 400, $badStatus['status'] );
	assertSame( 'invalid_query', $badStatus['error']['code'] );

	$badPage = postsApiResponse( array( 'page' => '0' ) );
	assertSame( 400, $badPage['status'] );
	assertSame( 'invalid_query', $badPage['error']['code'] );

	$badOrderby = postsApiResponse( array( 'orderby' => 'post_title; DROP TABLE' ) );
	assertSame( 400, $badOrderby['status'] );
	assertSame( 'invalid_query', $badOrderby['error']['code'] );
} );

test( 'Posts 接口：搜索自定义 post_type 不受白名单限制', static function (): void {
	$wpdb = postsQueryFixture();

	$wpdb->medoo()->insert( 'posts', array(
		'ID'          => 6,
		'post_title'  => 'Custom Topic Alpha',
		'post_type'   => 'topic',
		'post_status' => 'publish',
		'post_date'   => '2026-01-06 00:00:00',
	) );

	$response = postsApiResponse( array( 'post_type' => 'topic', 'search' => 'Alpha' ) );

	assertSame( 200, $response['status'] );
	assertSame( array( 6 ), array_column( $response['data']['items'], 'ID' ) );
} );

test( 'Posts 接口：默认不公开 meta，terms 仍输出', static function (): void {
	postsQueryFixture();

	$item = postsApiResponse( array( 'post__in' => '1' ) )['data']['items'][0];

	assertSame( array(), $item['meta'] );
	assertSame( array( 'category' => array(
		array( 'term_id' => 10, 'name' => 'News', 'slug' => 'news' ),
		array( 'term_id' => 11, 'name' => 'Featured', 'slug' => 'featured' ),
	) ), $item['terms'] );
} );

test( 'Posts 接口：白名单决定公开哪些 meta，缓存开关不影响输出', static function (): void {
	$allow = static fn (): array => array( 'color' );
	add_filter( 'wkr_posts_public_meta', $allow );

	try {
		postsQueryFixture();

		$item = postsApiResponse( array( 'post__in' => '1' ) )['data']['items'][0];
		assertSame( array( 'color' => array( 'blue' ) ), $item['meta'] );
		assertSame( array( 'category' => array(
			array( 'term_id' => 10, 'name' => 'News', 'slug' => 'news' ),
			array( 'term_id' => 11, 'name' => 'Featured', 'slug' => 'featured' ),
		) ), $item['terms'] );

		$noCache = postsApiResponse( array(
			'post__in'               => '1',
			'cache_results'          => 'false',
			'update_post_meta_cache' => 'false',
			'update_post_term_cache' => 'false',
		) );

		assertSame( $item['meta'], $noCache['data']['items'][0]['meta'] );
		assertSame( $item['terms'], $noCache['data']['items'][0]['terms'] );
	} finally {
		remove_filter( 'wkr_posts_public_meta', $allow );
	}
} );

test( 'PostsQueryParamsParser：omit_content 布尔转换', static function (): void {
	assertTrue( PostsQueryParamsParser::parse( array( 'omit_content' => 'true' ) )['omit_content'] );
	assertFalse( PostsQueryParamsParser::parse( array( 'omit_content' => 'false' ) )['omit_content'] );
} );

test( 'Posts 接口：omit_content 开启后正文不落地', static function (): void {
	postsQueryFixture();

	$full = postsApiResponse( array( 'post__in' => '1' ) )['data']['items'][0];
	assertTrue( array_key_exists( 'post_content', $full ) );

	$slim = postsApiResponse( array( 'post__in' => '1', 'omit_content' => 'true' ) )['data']['items'][0];
	assertFalse( array_key_exists( 'post_content', $slim ) );
	assertSame( $full['post_title'], $slim['post_title'] );
	assertSame( $full['terms'], $slim['terms'] );
} );

test( 'PostsQueryParamsParser：context=admin 持有 edit_posts 可按已知状态过滤', static function (): void {
	permissionFunctionFixture( array( 'editor' ) );
	resolvePermissionIdentity( permissionFunctionFixture( array( 'editor' ) )[1] );

	$parsed = PostsQueryParamsParser::parse( array( 'status' => 'draft', 'context' => 'admin' ) );
	assertSame( 'draft', $parsed['post_status'] );
	assertFalse( array_key_exists( 'author', $parsed ), 'editor 具备 manage_others，不受作者范围限制' );

	// 缺省查全部已知状态。
	$all = PostsQueryParamsParser::parse( array( 'context' => 'admin' ) );
	assertSame(
		array( 'publish', 'future', 'private', 'pending', 'draft', 'auto-draft' ),
		$all['post_status']
	);

	// 未知状态拒绝。
	$this_throws = static function (): void {
		PostsQueryParamsParser::parse( array( 'status' => 'bogus', 'context' => 'admin' ) );
	};
	try {
		$this_throws();
		fail( 'expected InvalidArgumentException' );
	} catch ( InvalidArgumentException $e ) {
		assertSame( 'status 不在允许的范围内', $e->getMessage() );
	}
} );

test( 'PostsQueryParamsParser：context=admin 普通作者限定为本人且覆盖传入作者', static function (): void {
	$fixture = permissionFunctionFixture( array( 'author' ) );
	resolvePermissionIdentity( $fixture[1] );

	$parsed = PostsQueryParamsParser::parse(
		array(
			'context' => 'admin',
			'status'  => 'draft',
			'author'  => '999',
		)
	);

	assertSame( 'draft', $parsed['post_status'], '作者仍可筛选自己的草稿' );
	assertSame( 7, $parsed['author'], '作者范围由服务端下发，不能由请求参数指定' );

	$public = PostsQueryParamsParser::parse( array( 'author' => '999' ) );
	assertSame( '999', $public['author'], '公开查询不受面板作者范围影响' );
} );

test( 'PostsQueryParamsParser：context=admin 未登录仍走公开白名单', static function (): void {
	permissionFunctionFixture( array( 'author' ) );

	$parsed = PostsQueryParamsParser::parse( array( 'context' => 'admin' ) );
	assertSame( 'publish', $parsed['post_status'] );

	try {
		PostsQueryParamsParser::parse( array( 'status' => 'draft', 'context' => 'admin' ) );
		fail( 'expected InvalidArgumentException' );
	} catch ( InvalidArgumentException $e ) {
		assertSame( 'status 不在允许的范围内', $e->getMessage() );
	}
} );
