<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\DB\Table\Posts;
use App\DB\Table\PostMeta;
use App\DB\Table\TermRelationships;
use App\DB\Table\TermTaxonomy;
use App\Http\Request;
use App\Router;
use App\Schema\PostStatuses;
use App\Service\TermService;

/**
 * post 写动作端到端：经 Router.dispatch 打通 HTTP -> 权限 -> 校验 -> Service -> 落库。
 *
 * 契约对齐 wnd-frontend 的 Wnd_Insert_Post：新增与更新同一个 insert 动作（带 post.ID 即更新），
 * 请求体按结构化分区 { post, meta, term }；发布状态由 PPC 默认策略裁决
 * （无发布权限降级 pending），类型建后不可变。新建（投稿）放行匿名，落 pending、作者 0；
 * 更新与删除未登录 401、缺字段 422、未知类型与无效 ID 400、对象级越权 403、发布一并写 meta 与 term。
 */

/**
 * 建立一条 sqlite 连接、配置鉴权、建表并按角色播种用户；返回可供 dispatch 的连接。
 *
 * @param array<int, array<int, string>> $rolesByUser 用户 ID 到角色列表
 * @param array<int, array<string, mixed>> $seedPosts 需要预置的文章行（含 ID、post_author 等）
 * @return Database 鉴权与表类共用同一连接的 Database
 */
function postActionFixture( array $rolesByUser, array $seedPosts = array() ): Database {
	$values               = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );
	resetCacheState();
	resetCacheState();

	$database = new Database( $config );
	$medoo    = $database->connection();
	$GLOBALS['wpdb'] = $database->wpdb();

	$medoo->exec( 'CREATE TABLE wp_posts (
		ID INTEGER PRIMARY KEY,
		post_author INTEGER DEFAULT 0,
		post_date TEXT DEFAULT "",
		post_date_gmt TEXT DEFAULT "",
		post_content TEXT DEFAULT "",
		post_title TEXT DEFAULT "",
		post_excerpt TEXT DEFAULT "",
		post_status TEXT DEFAULT "publish",
		post_password TEXT DEFAULT "",
		post_name TEXT DEFAULT "",
		post_modified TEXT DEFAULT "",
		post_modified_gmt TEXT DEFAULT "",
		post_parent INTEGER DEFAULT 0,
		menu_order INTEGER DEFAULT 0,
		post_type TEXT DEFAULT "post",
		post_mime_type TEXT DEFAULT ""
	)' );
	$medoo->exec( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_terms ( term_id INTEGER PRIMARY KEY, name TEXT, slug TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_term_taxonomy ( term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT, description TEXT DEFAULT "", parent INTEGER DEFAULT 0, count INTEGER DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_term_relationships ( object_id INTEGER, term_taxonomy_id INTEGER, PRIMARY KEY ( object_id, term_taxonomy_id ) )' );
	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY, user_login TEXT, user_pass TEXT DEFAULT "", user_email TEXT DEFAULT "", user_status INTEGER DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE IF NOT EXISTS wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );
	createPostRelatedTables( $medoo );

	foreach ( $rolesByUser as $userId => $roles ) {
		$medoo->insert( 'users', array( 'ID' => $userId ) );
		$caps = array();
		foreach ( $roles as $role ) {
			$caps[ $role ] = true;
		}
		$medoo->insert( 'usermeta', array( 'user_id' => $userId, 'meta_key' => 'wp_capabilities', 'meta_value' => serialize( $caps ) ) );
	}

	foreach ( $seedPosts as $post ) {
		$medoo->insert( 'posts', $post );
	}

	return $database;
}

/**
 * 以指定登录身份（null 表示匿名）POST 一个写动作，返回解析后的响应信封。
 *
 * @param Database $database 已建库的数据库
 * @param string $path 形如 /api/action/post/insert
 * @param ?int $asUserId 签发令牌的用户 ID，null 为匿名
 * @param array<string, mixed> $body 作为 $_POST 的请求体（结构化分区）
 * @return array<string, mixed> 解析后的响应
 */
function postAction( Database $database, string $path, ?int $asUserId, array $body ): array {
	$backupServer = $_SERVER;
	$backupPost   = $_POST;
	$backupGet    = $_GET;
	$backupCookie = $_COOKIE;

	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['REQUEST_URI']    = $path;
	unset( $_SERVER['CONTENT_TYPE'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_AUTHORIZATION'] );
	$_POST   = $body;
	$_GET    = array();
	$_COOKIE = array();
	if ( $asUserId !== null ) {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Token::signToken( $asUserId );
	}

	try {
		$request = Request::fromGlobals();
		// 模拟 Application::handle() 的请求级身份初始化；直调 Router 不会做这一步。
		Auth::clearCurrentUser();
		Auth::resolveUser( $request, $database );
		$response = ( new Router( $database ) )->dispatch( $request );

		$level = error_reporting( 0 );
		ob_start();
		$response->send();
		$raw = (string) ob_get_clean();
		error_reporting( $level );

		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : array();
	} finally {
		$_SERVER = $backupServer;
		$_POST   = $backupPost;
		$_GET    = $backupGet;
		$_COOKIE = $backupCookie;
	}
}

/**
 * 以指定登录身份（null 表示匿名）GET 一个查询接口，返回解析后的响应信封。
 *
 * @param Database $database 已建库的数据库
 * @param string $path 形如 /api/query/post/edit
 * @param ?int $asUserId 签发令牌的用户 ID，null 为匿名
 * @param array<string, mixed> $query 作为 $_GET 的查询参数
 * @return array<string, mixed> 解析后的响应
 */
function queryAction( Database $database, string $path, ?int $asUserId, array $query = array() ): array {
	$backupServer = $_SERVER;
	$backupGet    = $_GET;
	$backupCookie = $_COOKIE;

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = $path;
	unset( $_SERVER['CONTENT_TYPE'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_AUTHORIZATION'] );
	$_GET    = $query;
	$_COOKIE = array();
	if ( $asUserId !== null ) {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Token::signToken( $asUserId );
	}

	try {
		$request = Request::fromGlobals();
		// 模拟 Application::handle() 的请求级身份初始化；直调 Router 不会做这一步。
		// 部分用例另建查询库覆盖 $GLOBALS['wpdb']，身份解析时暂指回角色所在的 $database。
		Auth::clearCurrentUser();
		$wpdbBackup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $database->wpdb();
		Auth::resolveUser( $request, $database );
		if ( $wpdbBackup === null ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $wpdbBackup;
		}
		$response = ( new Router( $database ) )->dispatch( $request );

		$level = error_reporting( 0 );
		ob_start();
		$response->send();
		$raw = (string) ob_get_clean();
		error_reporting( $level );

		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : array();
	} finally {
		$_SERVER = $backupServer;
		$_GET    = $backupGet;
		$_COOKIE = $backupCookie;
	}
}

test( '匿名投稿成功：pending、作者为 0', function (): void {
	$database = postActionFixture( array() );
	$body     = postAction( $database, '/api/action/post/insert', null, array( 'post' => array( 'post_title' => 'Guest' ) ) );

	assertSame( 200, $body['status'] );
	$post = ( new Posts() )->get( (int) $body['data']['ID'] );
	assertSame( 'pending', $post['post_status'] );
	assertSame( 0, (int) $post['post_author'] );
} );

test( '新建接受发布日期，但不接受作者、密码、排序等管理列', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array(
				'post_title'    => 'Clean',
				'post_author'   => 999,
				'post_date'     => '2030-01-01 00:00:00',
				'post_password' => 'hacked',
				'menu_order'    => 99,
			),
		)
	);

	assertSame( 200, $body['status'] );
	$post = ( new Posts() )->get( (int) $body['data']['ID'] );
	assertSame( 7, (int) $post['post_author'] );
	assertSame( '2030-01-01 00:00:00', $post['post_date'] );
	assertSame( '', $post['post_password'] );
	assertSame( 0, (int) $post['menu_order'] );
} );

test( '匿名投稿请求发布态降级为 pending', function (): void {
	$database = postActionFixture( array() );
	$body     = postAction( $database, '/api/action/post/insert', null, array( 'post' => array( 'post_title' => 'Guest', 'post_status' => 'publish' ) ) );

	assertSame( 200, $body['status'] );
	assertSame( 'pending', ( new Posts() )->get( (int) $body['data']['ID'] )['post_status'] );
} );

test( '匿名无法直接写草稿，一律待审', function (): void {
	$database = postActionFixture( array() );
	$body     = postAction( $database, '/api/action/post/insert', null, array( 'post' => array( 'post_title' => 'Guest', 'post_status' => 'draft' ) ) );

	assertSame( 200, $body['status'] );
	assertSame( 'pending', ( new Posts() )->get( (int) $body['data']['ID'] )['post_status'] );
} );

test( '匿名投稿超过限流阈值返回 429', function (): void {
	$database = postActionFixture( array() );

	$last = array();
	for ( $i = 0; $i < 11; $i++ ) {
		$last = postAction( $database, '/api/action/post/insert', null, array( 'post' => array( 'post_title' => 'N' . $i ) ) );
	}

	assertSame( 429, $last['status'] );
	assertSame( 'rate_limited', $last['error']['code'] );
} );

test( '更新与删除未登录返回 401', function (): void {
	$database = postActionFixture(
		array(),
		array( array( 'ID' => 101, 'post_title' => 'Any', 'post_author' => 7, 'post_status' => 'pending' ) )
	);

	$update = postAction( $database, '/api/action/post/insert', null, array( 'post' => array( 'ID' => '101', 'post_excerpt' => 'x' ) ) );
	assertSame( 401, $update['status'] );
	assertSame( 'unauthorized', $update['error']['code'] );

	$delete = postAction( $database, '/api/action/post/delete', null, array( 'post' => array( 'ID' => '101' ) ) );
	assertSame( 401, $delete['status'] );
	assertSame( true, ( new Posts() )->get( 101 ) !== null );
} );

test( '匿名传不存在的 ID 一律 401，不泄露文章是否存在', function (): void {
	$database = postActionFixture( array() );

	$update = postAction( $database, '/api/action/post/insert', null, array( 'post' => array( 'ID' => '999', 'post_excerpt' => 'x' ) ) );
	assertSame( 401, $update['status'] );

	$delete = postAction( $database, '/api/action/post/delete', null, array( 'post' => array( 'ID' => '999' ) ) );
	assertSame( 401, $delete['status'] );

	$status = postAction( $database, '/api/action/post/update-status', null, array( 'post' => array( 'ID' => '999', 'post_status' => 'draft' ) ) );
	assertSame( 401, $status['status'] );
} );

test( '新建不传状态默认 pending，作者为当前用户', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$body     = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'Hello' ) ) );

	assertSame( 200, $body['status'] );
	$postId = (int) $body['data']['ID'];
	$post   = ( new Posts() )->get( $postId );
	assertSame( 'pending', $post['post_status'] );
	assertSame( 7, (int) $post['post_author'] );
} );

test( '作者请求 publish 无发布权限降级为 pending 而非报错', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$body     = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'Hi', 'post_status' => 'publish' ) ) );

	assertSame( 200, $body['status'] );
	assertSame( 'pending', ( new Posts() )->get( (int) $body['data']['ID'] )['post_status'] );
	assertSame( 1, ( new Posts() )->count() );
} );

test( '编辑请求 publish 落库为 publish', function (): void {
	$database = postActionFixture( array( 7 => array( 'editor' ) ) );
	$body     = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'News', 'post_status' => 'publish' ) ) );

	assertSame( 200, $body['status'] );
	assertSame( 'publish', ( new Posts() )->get( (int) $body['data']['ID'] )['post_status'] );
} );

test( '编辑不传状态默认 publish', function (): void {
	$database = postActionFixture( array( 7 => array( 'editor' ) ) );
	$body     = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'News' ) ) );

	assertSame( 200, $body['status'] );
	assertSame( 'publish', ( new Posts() )->get( (int) $body['data']['ID'] )['post_status'] );
} );

test( 'post/insert 公开状态回传详情链接，非公开状态回传预览链接', function (): void {
	$database = postActionFixture( array( 7 => array( 'editor' ) ) );
	$created  = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'News', 'post_status' => 'publish' ) ) );

	assertSame( 200, $created['status'] );
	assertSame( '/post/' . $created['data']['ID'], $created['data']['post_url'] );

	// 提交待审内容回传带 preview 的链接，供作者或管理员查看。
	$pending = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'Draft', 'post_status' => 'pending' ) ) );
	assertSame( 200, $pending['status'] );
	assertSame( '/post/' . $pending['data']['ID'] . '?preview=true', $pending['data']['post_url'] );

	// 作者无发布权限时更新已发布文章存为副本，用原文类型段 + 副本 ID 生成预览链接。
	$revisionDatabase = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$revision = postAction( $revisionDatabase, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed' ) ) );

	assertSame( 200, $revision['status'] );
	assertSame( '/post/' . $revision['data']['ID'] . '?preview=true', $revision['data']['post_url'] );
} );

test( '作者请求 future 降级为 pending，不产生定时发布', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$body     = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array(
				'post_title'  => 'Scheduled',
				'post_status' => 'future',
				'post_date'   => '2030-01-01 00:00:00',
			),
		)
	);

	assertSame( 200, $body['status'] );
	$post = ( new Posts() )->get( (int) $body['data']['ID'] );
	assertSame( 'pending', $post['post_status'] );
} );

test( '状态过滤器不能让普通用户写入 future 绕过审核', function (): void {
	$database    = postActionFixture( array( 7 => array( 'author' ) ) );
	$forceFuture = static fn (): string => 'future';
	add_filter( 'wkr_insert_post_status', $forceFuture );

	try {
		$body = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'Scheduled' ) ) );
	} finally {
		remove_filter( 'wkr_insert_post_status', $forceFuture );
	}

	assertSame( 403, $body['status'] );
	assertSame( 'publish_denied', $body['error']['code'] );
	assertSame( 0, ( new Posts() )->count() );
} );

test( '编辑可写入 future 定时发布', function (): void {
	$database = postActionFixture( array( 8 => array( 'editor' ) ) );
	$body     = postAction(
		$database,
		'/api/action/post/insert',
		8,
		array(
			'post' => array(
				'post_title'  => 'Scheduled',
				'post_status' => 'future',
				'post_date'   => '2030-01-01 00:00:00',
			),
		)
	);

	assertSame( 200, $body['status'] );
	$post = ( new Posts() )->get( (int) $body['data']['ID'] );
	assertSame( 'future', $post['post_status'] );
	assertSame( '2030-01-01 00:00:00', $post['post_date'] );
} );

test( '作者可存草稿，落库为 draft', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$body     = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'WIP', 'post_status' => 'draft' ) ) );

	assertSame( 200, $body['status'] );
	assertSame( 'draft', ( new Posts() )->get( (int) $body['data']['ID'] )['post_status'] );
} );

test( 'post/insert 拒绝内部态与任意状态字符串，与 update-status 同口径', function (): void {
	$database = postActionFixture( array( 8 => array( 'editor' ) ) );

	foreach ( array( 'trash', 'inherit', 'auto-draft', 'unknown-status', '' ) as $status ) {
		$body = postAction(
			$database,
			'/api/action/post/insert',
			8,
			array( 'post' => array( 'post_title' => 'Bad Status', 'post_status' => $status ) )
		);

		assertSame( 422, $body['status'], '状态 ' . $status . ' 应被拒绝' );
		assertSame( 'validation_failed', $body['error']['code'] );
		assertTrue( isset( $body['error']['errors']['post_status'] ) );
		assertSame( null, $body['data'] );
	}

	assertSame( 0, ( new Posts() )->count() );
} );

test( '匿名投稿与更新文章提交非法状态同样返回 422 且不落库', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Mine', 'post_author' => 7, 'post_status' => 'pending' ) )
	);

	$anonymous = postAction( $database, '/api/action/post/insert', null, array( 'post' => array( 'post_title' => 'Guest', 'post_status' => 'trash' ) ) );
	assertSame( 422, $anonymous['status'] );
	assertTrue( isset( $anonymous['error']['errors']['post_status'] ) );

	$update = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed', 'post_status' => 'inherit' ) ) );
	assertSame( 422, $update['status'] );
	assertTrue( isset( $update['error']['errors']['post_status'] ) );
	assertSame( 'Mine', ( new Posts() )->get( 101 )['post_title'] );
	assertSame( 1, ( new Posts() )->count() );
} );

test( '状态过滤器改写为非可写状态时在落库前拦下', function (): void {
	$database = postActionFixture( array( 8 => array( 'editor' ) ) );
	$force    = static fn (): string => 'trash';
	add_filter( 'wkr_insert_post_status', $force );

	try {
		$body = postAction( $database, '/api/action/post/insert', 8, array( 'post' => array( 'post_title' => 'Filtered' ) ) );
	} finally {
		remove_filter( 'wkr_insert_post_status', $force );
	}

	assertSame( 422, $body['status'] );
	assertTrue( isset( $body['error']['errors']['post_status'] ) );
	assertSame( 0, ( new Posts() )->count() );
} );

test( '缺少 post_title 返回 422 且定位到字段', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$body     = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_content' => 'no title' ) ) );

	assertSame( 422, $body['status'] );
	assertSame( 'validation_failed', $body['error']['code'] );
	assertTrue( isset( $body['error']['errors']['post_title'] ) );
	assertSame( null, $body['data'] );
} );

test( '未知 post_type 返回 400', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$body     = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'X', 'post_type' => 'product' ) ) );

	assertSame( 400, $body['status'] );
	assertSame( 0, ( new Posts() )->count() );
} );

test( '新建不传 post_name 自动生成非空 slug', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$body     = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'Auto Slug' ) ) );

	assertSame( 200, $body['status'] );
	assertSame( true, ( new Posts() )->get( (int) $body['data']['ID'] )['post_name'] !== '' );
} );

test( '更新自己的文章成功、更新他人返回 403', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'author' ) ),
		array(
			array( 'ID' => 101, 'post_title' => 'Mine', 'post_author' => 7, 'post_status' => 'pending' ),
			array( 'ID' => 102, 'post_title' => 'Theirs', 'post_author' => 8, 'post_status' => 'pending' ),
		)
	);

	$own = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_excerpt' => 'Updated' ) ) );
	assertSame( 200, $own['status'] );
	assertSame( 'Updated', ( new Posts() )->get( 101 )['post_excerpt'] );

	$foreign = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '102', 'post_excerpt' => 'Hacked' ) ) );
	assertSame( 403, $foreign['status'] );
} );

test( '更新不接受请求传入的 post_author，归属保持不变', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'author' ), 9 => array( 'editor' ) ),
		array(
			array( 'ID' => 101, 'post_title' => 'Mine', 'post_author' => 7, 'post_status' => 'pending' ),
			array( 'ID' => 102, 'post_title' => 'Theirs', 'post_author' => 8, 'post_status' => 'pending' ),
		)
	);

	$own = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_author' => 8, 'post_excerpt' => 'x' ) ) );
	assertSame( 200, $own['status'] );
	assertSame( 7, (int) ( new Posts() )->get( 101 )['post_author'] );

	$foreign = postAction( $database, '/api/action/post/insert', 9, array( 'post' => array( 'ID' => '102', 'post_author' => 9, 'post_excerpt' => 'x' ) ) );
	assertSame( 200, $foreign['status'] );
	assertSame( 8, (int) ( new Posts() )->get( 102 )['post_author'] );
} );

test( '更新接受发布日期，但不接受作者、密码、排序等管理列', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Mine', 'post_author' => 7, 'post_status' => 'pending', 'post_date' => '2020-01-01 00:00:00' ) )
	);

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array(
				'ID'            => '101',
				'post_author'   => 8,
				'post_date'     => '2030-01-01 00:00:00',
				'post_password' => 'hacked',
				'menu_order'    => 99,
				'post_excerpt'  => 'valid',
			),
		)
	);

	assertSame( 200, $body['status'] );
	$post = ( new Posts() )->get( 101 );
	assertSame( 7, (int) $post['post_author'] );
	assertSame( '2030-01-01 00:00:00', $post['post_date'] );
	assertSame( '', $post['post_password'] );
	assertSame( 0, (int) $post['menu_order'] );
	assertSame( 'valid', $post['post_excerpt'] );
} );

test( '编辑可更新他人文章', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'editor' ), 8 => array( 'author' ) ),
		array( array( 'ID' => 102, 'post_title' => 'Theirs', 'post_author' => 8, 'post_status' => 'pending' ) )
	);

	$body = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '102', 'post_excerpt' => 'Edited' ) ) );

	assertSame( 200, $body['status'] );
	assertSame( 'Edited', ( new Posts() )->get( 102 )['post_excerpt'] );
} );

test( '更新忽略请求传入的 post_type，保留原类型', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Origin', 'post_author' => 7, 'post_status' => 'pending', 'post_type' => 'post' ) )
	);

	$body = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_type' => 'page', 'post_excerpt' => 'e' ) ) );

	assertSame( 200, $body['status'] );
	assertSame( 'post', ( new Posts() )->get( 101 )['post_type'] );
} );

test( '更新不存在的文章返回 400 参数错误', function (): void {
	$database = postActionFixture( array( 7 => array( 'editor' ) ) );
	$body     = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '999', 'post_excerpt' => 'x' ) ) );

	assertSame( 400, $body['status'] );
	assertSame( 'post_not_found', $body['error']['code'] );
} );

test( '作者删除自己的文章成功，删除他人的文章 403', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'author' ) ),
		array(
			array( 'ID' => 101, 'post_title' => 'Mine', 'post_author' => 7, 'post_status' => 'pending' ),
			array( 'ID' => 102, 'post_title' => 'Theirs', 'post_author' => 8, 'post_status' => 'pending' ),
		)
	);

	$own = postAction( $database, '/api/action/post/delete', 7, array( 'post' => array( 'ID' => '101' ) ) );
	assertSame( 200, $own['status'] );
	assertSame( null, ( new Posts() )->get( 101 ) );

	$foreign = postAction( $database, '/api/action/post/delete', 7, array( 'post' => array( 'ID' => '102' ) ) );
	assertSame( 403, $foreign['status'] );
	assertSame( true, ( new Posts() )->get( 102 ) !== null );
} );

test( 'post 写入 term 分区支持名称与已有 ID 混用，新名称按 WP 语义复用或建项', function (): void {
	$database   = postActionFixture( array( 7 => array( 'editor' ) ) );
	$existingId = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'post_title' => 'Tagged Post', 'post_status' => 'publish' ),
			'term' => array(
				'category' => array( $existingId ),
				'post_tag' => array( 'Rock', 'rock', 'Jazz' ),
			),
		)
	);
	assertSame( 200, $body['status'] );

	$postId = (int) $body['data']['ID'];
	$rows   = ( new TermRelationships() )->select( array( 'object_id' => $postId ), array( 'term_taxonomy_id' ) );
	$ids    = array_map( static fn ( array $row ): int => (int) $row['term_taxonomy_id'], $rows );

	assertSame( 3, count( $ids ), '大小写不同的同名标签只关联一项' );
	assertTrue( in_array( $existingId, $ids, true ) );
	assertSame( 3, ( new TermTaxonomy() )->count(), '两条分类法下共三个关联行：News / Rock / Jazz' );
} );

test( '非层级分类法已有项提交 slug 时复用原项，不按名称新建', function (): void {
	$database    = postActionFixture( array( 7 => array( 'editor' ) ) );
	$termService = new TermService();
	// name 与 slug 刻意不同：后端若按 name 查 'rock-music' 会落空并新建，用例即可抓住偏差。
	$existingId = (int) $termService->create( array( 'taxonomy' => 'post_tag', 'name' => 'Rock Music' ) );

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'post_title' => 'Slug Post', 'post_status' => 'publish' ),
			'term' => array( 'post_tag' => array( 'rock-music' ) ),
		)
	);
	assertSame( 200, $body['status'] );

	$postId = (int) $body['data']['ID'];
	$rows   = ( new TermRelationships() )->select( array( 'object_id' => $postId ), array( 'term_taxonomy_id' ) );
	$ids    = array_map( static fn ( array $row ): int => (int) $row['term_taxonomy_id'], $rows );

	assertSame( array( $existingId ), $ids, '提交 slug 应复用已有 term_taxonomy_id' );
	assertSame( 1, ( new TermTaxonomy() )->count(), '复用成功时不应新建 term_taxonomy 行' );
} );

test( '发布一并写入 meta 与 term，而不只动 posts 表', function (): void {
	$database   = postActionFixture( array( 7 => array( 'editor' ) ) );
	$categoryId = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'post_title' => 'Rich Post', 'post_status' => 'publish' ),
			'meta' => array( 'views' => 5 ),
			'term' => array( 'category' => array( $categoryId ) ),
		)
	);

	assertSame( 200, $body['status'] );
	$postId = (int) $body['data']['ID'];
	assertSame( 'publish', ( new Posts() )->get( $postId )['post_status'] );
	assertSame( '5', ( new PostMeta() )->getValue( $postId, 'views' ) );
	assertSame( 1, count( ( new TermRelationships() )->select( array( 'object_id' => $postId ) ) ) );
} );

test( '编辑上下文：未登录 401', function (): void {
	$database = postActionFixture( array() );

	$body = queryAction( $database, '/api/query/post/edit', null, array( 'id' => '101' ) );

	assertSame( 401, $body['status'] );
	assertSame( 'unauthorized', $body['error']['code'] );
} );

test( '编辑上下文：不带 id 复用同一篇 auto-draft，作者归属当前用户', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );

	$first = queryAction( $database, '/api/query/post/edit', 7 );
	assertSame( 200, $first['status'] );
	$draftId = (int) $first['data']['post']['ID'];
	assertSame( 'Auto-draft', $first['data']['post']['post_title'] );
	assertSame( 'auto-draft', $first['data']['post']['post_status'] );

	$second = queryAction( $database, '/api/query/post/edit', 7 );
	assertSame( $draftId, (int) $second['data']['post']['ID'] );
	assertSame( 7, (int) $second['data']['post']['post_author'] );
	assertSame( 1, ( new Posts() )->count(), '两次装载只应有一篇自动草稿' );
} );

test( '编辑上下文：接管他人超过一天未编辑的草稿并清空 meta', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'author' ) ),
		array(
			array( 'ID' => 201, 'post_title' => 'Auto-draft', 'post_author' => 8, 'post_status' => 'auto-draft', 'post_date' => date( 'Y-m-d H:i:s', time() - 90000 ), 'post_type' => 'post' ),
		)
	);
	( new PostMeta() )->setValue( 201, 'stale', 'old' );

	$body = queryAction( $database, '/api/query/post/edit', 7 );

	assertSame( 200, $body['status'] );
	assertSame( 201, (int) $body['data']['post']['ID'] );
	assertSame( 7, (int) $body['data']['post']['post_author'] );
	assertSame( array(), $body['data']['meta'], '接管草稿应清空原有 meta' );
	assertSame( 1, ( new Posts() )->count() );
} );

test( '编辑上下文：带 id 返回 post / meta / terms / term_options', function (): void {
	$database   = postActionFixture( array( 7 => array( 'author' ) ) );
	$categoryId = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'post_title' => 'Loaded', 'post_status' => 'draft' ),
			'meta' => array( 'views' => 3 ),
			'term' => array( 'category' => array( $categoryId ) ),
		)
	);
	$postId = (int) $created['data']['ID'];

	$context = queryAction( $database, '/api/query/post/edit', 7, array( 'id' => (string) $postId ) );
	assertSame( 200, $context['status'] );
	assertSame( 'Loaded', $context['data']['post']['post_title'] );
	assertSame( '3', $context['data']['meta']['views'] );
	assertSame( 'News', $context['data']['terms']['category'][0]['name'] );
	assertSame( $categoryId, (int) $context['data']['terms']['category'][0]['term_taxonomy_id'] );
	assertSame( true, isset( $context['data']['term_options']['category'] ), 'post 类型应声明 category 分类法' );
	assertSame( 'News', $context['data']['term_options']['category'][0]['name'] );
	assertSame( array(), $context['data']['term_options']['category'][0]['children'] );
} );

test( '编辑上下文：他人文章 403', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'author' ) ),
		array( array( 'ID' => 102, 'post_title' => 'Theirs', 'post_author' => 7, 'post_status' => 'auto-draft' ) )
	);

	$body = queryAction( $database, '/api/query/post/edit', 8, array( 'id' => '102' ) );

	assertSame( 403, $body['status'] );
} );

test( '作者改已发布内容落待审 revision，原文不变', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_content' => 'Body', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);

	$body = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed' ) ) );

	assertSame( 200, $body['status'] );
	$source = ( new Posts() )->get( 101 );
	assertSame( 'Live', $source['post_title'] );
	assertSame( 'publish', $source['post_status'] );
	assertSame( 1, ( new Posts() )->count( array( 'post_type' => 'revision' ) ) );
	$revision = ( new Posts() )->get( (int) $body['data']['ID'] );
	assertSame( 'revision', $revision['post_type'] );
	assertSame( 101, (int) $revision['post_parent'] );
	assertSame( 'pending', $revision['post_status'] );
	assertSame( 'Changed', $revision['post_title'] );
	assertSame( 'Body', $revision['post_content'] );
} );

test( '作者用 draft / private 改已发布内容仍走待审副本，原文不变', function (): void {
	foreach ( array( 'draft', 'private' ) as $status ) {
		$database = postActionFixture(
			array( 7 => array( 'author' ) ),
			array( array( 'ID' => 101, 'post_title' => 'Live', 'post_content' => 'Body', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
		);

		$body = postAction(
			$database,
			'/api/action/post/insert',
			7,
			array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed', 'post_status' => $status ) )
		);

		assertSame( 200, $body['status'] );
		$source = ( new Posts() )->get( 101 );
		assertSame( 'Live', $source['post_title'] );
		assertSame( 'Body', $source['post_content'] );
		assertSame( 'publish', $source['post_status'] );
		assertSame( 1, ( new Posts() )->count( array( 'post_type' => 'revision' ) ) );
		$revision = ( new Posts() )->get( (int) $body['data']['ID'] );
		assertSame( 'revision', $revision['post_type'] );
		assertSame( 'pending', $revision['post_status'] );
		assertSame( 'Changed', $revision['post_title'] );
	}
} );

test( '重复编辑已发布内容复用同一条 revision', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);

	$first  = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'First' ) ) );
	$second = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Second' ) ) );

	assertSame( 200, $first['status'] );
	assertSame( 200, $second['status'] );
	assertSame( $first['data']['ID'], $second['data']['ID'] );
	assertSame( 1, ( new Posts() )->count( array( 'post_type' => 'revision' ) ) );
	assertSame( 'Second', ( new Posts() )->get( (int) $second['data']['ID'] )['post_title'] );
} );

test( '复用 revision 时未带分类分区不清空首次保存的分类', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$categoryId = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );

	$first  = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'ID' => '101', 'post_title' => 'First' ),
			'term' => array( 'category' => array( $categoryId ) ),
		)
	);
	$second = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Second' ) ) );

	assertSame( 200, $first['status'] );
	assertSame( 200, $second['status'] );
	assertSame( $first['data']['ID'], $second['data']['ID'] );
	assertSame( 1, count( ( new TermRelationships() )->select( array( 'object_id' => (int) $second['data']['ID'] ) ) ), '复用时未带分类不应清空首次分类' );
} );

test( '编辑 revision 自身直接更新，不派生新副本', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);

	$created   = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'First' ) ) );
	$revisionId = (int) $created['data']['ID'];
	$again     = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => (string) $revisionId, 'post_title' => 'Edited' ) ) );

	assertSame( 200, $again['status'] );
	assertSame( $revisionId, (int) $again['data']['ID'] );
	assertSame( 1, ( new Posts() )->count( array( 'post_type' => 'revision' ) ) );
	assertSame( 'Edited', ( new Posts() )->get( $revisionId )['post_title'] );
} );

test( 'editor 编辑 revision 仍保持 pending，原文不变，发布须走 update-status', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);

	$created    = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed' ) ) );
	$revisionId = (int) $created['data']['ID'];

	// 管理员带 publish 编辑副本，状态仍归一化为 pending，原文不被覆盖。
	$edited = postAction(
		$database,
		'/api/action/post/insert',
		8,
		array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'publish', 'post_title' => 'Editor tweak' ) )
	);

	assertSame( 200, $edited['status'] );
	assertSame( 'pending', ( new Posts() )->get( $revisionId )['post_status'] );
	assertSame( 'Editor tweak', ( new Posts() )->get( $revisionId )['post_title'] );
	assertSame( 'Live', ( new Posts() )->get( 101 )['post_title'] );
	assertSame( 'publish', ( new Posts() )->get( 101 )['post_status'] );
	assertSame( '/post/' . $revisionId . '?preview=true', $edited['data']['post_url'] );

	// 应用修改仍须走 update-status 审核，正文恢复到原文、副本删除。
	$review = postAction( $database, '/api/action/post/update-status', 8, array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'publish' ) ) );
	assertSame( 200, $review['status'] );
	assertSame( 101, (int) $review['data']['ID'] );
	assertSame( 'Editor tweak', ( new Posts() )->get( 101 )['post_title'] );
	assertSame( null, ( new Posts() )->get( $revisionId ) );
} );

test( 'editor 通过 revision 后正文/meta/分类恢复到原文，副本删除', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_content' => 'Body', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$categoryId = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'ID' => '101', 'post_title' => 'Changed' ),
			'meta' => array( 'views' => 99, 'extra' => 'v' ),
			'term' => array( 'category' => array( $categoryId ) ),
		)
	);
	$revisionId = (int) $created['data']['ID'];

	$denied = postAction( $database, '/api/action/post/update-status', 7, array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'publish' ) ) );
	assertSame( 403, $denied['status'] );
	assertSame( 'publish_denied', $denied['error']['code'] );

	$review = postAction( $database, '/api/action/post/update-status', 8, array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'publish' ) ) );

	assertSame( 200, $review['status'] );
	assertSame( 101, (int) $review['data']['ID'] );
	$source = ( new Posts() )->get( 101 );
	assertSame( 'Changed', $source['post_title'] );
	assertSame( 'publish', $source['post_status'] );
	assertSame( null, ( new Posts() )->get( $revisionId ) );
	assertSame( 'v', ( new PostMeta() )->getValue( 101, 'extra' ) );
	assertSame( '99', ( new PostMeta() )->getValue( 101, 'views' ) );
	assertSame( 1, count( ( new TermRelationships() )->select( array( 'object_id' => 101 ) ) ) );
} );

test( '编辑层级分类：parent 按 term_id 挂载，term_id 与 term_taxonomy_id 不等时子项仍挂到父项', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 103, 'post_title' => 'Hier', 'post_author' => 7, 'post_status' => 'draft', 'post_type' => 'post' ) )
	);
	$medoo = $database->connection();

	// 父项：term_id=50 / term_taxonomy_id=1；子项：term_id=60 / term_taxonomy_id=2 / parent=50（父项 term_id）。
	$medoo->insert( 'terms', array( 'term_id' => 50, 'name' => 'Parent', 'slug' => 'parent' ) );
	$medoo->insert( 'term_taxonomy', array( 'term_taxonomy_id' => 1, 'term_id' => 50, 'taxonomy' => 'category', 'parent' => 0 ) );
	$medoo->insert( 'terms', array( 'term_id' => 60, 'name' => 'Child', 'slug' => 'child' ) );
	$medoo->insert( 'term_taxonomy', array( 'term_taxonomy_id' => 2, 'term_id' => 60, 'taxonomy' => 'category', 'parent' => 50 ) );

	$context = queryAction( $database, '/api/query/post/edit', 7, array( 'id' => '103' ) );
	assertSame( 200, $context['status'] );

	$tree = $context['data']['term_options']['category'];
	assertSame( 1, count( $tree ), '只有父项留在根层' );
	assertSame( 'Parent', $tree[0]['name'] );
	assertSame( 1, count( $tree[0]['children'] ), '子项按 term_id 挂到父项，未因 ID 空间错位掉到根层' );
	assertSame( 'Child', $tree[0]['children'][0]['name'] );
	assertSame( 2, (int) $tree[0]['children'][0]['term_taxonomy_id'], '输出仍保留 term_taxonomy_id 供前端作选中值' );
} );

test( '编辑 revision 时按原文类型返回分类选项', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);

	$created    = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed' ) ) );
	$revisionId = (int) $created['data']['ID'];
	$context    = queryAction( $database, '/api/query/post/edit', 7, array( 'id' => (string) $revisionId ) );

	assertSame( 200, $context['status'] );
	assertSame( 'revision', $context['data']['post']['post_type'] );
	assertSame( true, isset( $context['data']['term_options']['category'] ) );
} );

test( '原文已有待审副本时禁止装载编辑，返回副本编辑链接供重新编辑', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);

	$created    = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed' ) ) );
	$revisionId = (int) $created['data']['ID'];

	$denied = queryAction( $database, '/api/query/post/edit', 7, array( 'id' => '101' ) );
	assertSame( 422, $denied['status'] );
	assertSame( '/dashboard?module=post/post-form&post_id=' . $revisionId, $denied['error']['errors']['revision_edit_url'] );

	// 副本自身仍可编辑，链接指向它才不会卡死。
	$revisionContext = queryAction( $database, '/api/query/post/edit', 7, array( 'id' => (string) $revisionId ) );
	assertSame( 200, $revisionContext['status'] );
} );

test( '状态动作：缺 ID 与非法状态返回 422 并定位字段', function (): void {
	$database = postActionFixture( array( 7 => array( 'editor' ) ) );

	$missing = postAction( $database, '/api/action/post/update-status', 7, array( 'post' => array( 'post_status' => 'publish' ) ) );
	assertSame( 422, $missing['status'] );
	assertTrue( isset( $missing['error']['errors']['post'] ) );

	$invalid = postAction( $database, '/api/action/post/update-status', 7, array( 'post' => array( 'ID' => '101', 'post_status' => 'trash' ) ) );
	assertSame( 422, $invalid['status'] );
	assertTrue( isset( $invalid['error']['errors']['post_status'] ) );
} );

test( '状态动作：未登录 401、他人文章 403、不存在的 ID 400', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Mine', 'post_author' => 7, 'post_status' => 'pending', 'post_type' => 'post' ) )
	);

	$anonymous = postAction( $database, '/api/action/post/update-status', null, array( 'post' => array( 'ID' => '101', 'post_status' => 'draft' ) ) );
	assertSame( 401, $anonymous['status'] );

	$foreign = postAction( $database, '/api/action/post/update-status', 8, array( 'post' => array( 'ID' => '101', 'post_status' => 'draft' ) ) );
	assertSame( 403, $foreign['status'] );

	$missing = postAction( $database, '/api/action/post/update-status', 7, array( 'post' => array( 'ID' => '999', 'post_status' => 'draft' ) ) );
	assertSame( 400, $missing['status'] );
	assertSame( 'post_not_found', $missing['error']['code'] );
} );

test( '状态动作：作者不能把待审内容直接改为发布或定时，草稿等非公开状态仍可改', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Mine', 'post_author' => 7, 'post_status' => 'pending', 'post_type' => 'post' ) )
	);

	$publish = postAction( $database, '/api/action/post/update-status', 7, array( 'post' => array( 'ID' => '101', 'post_status' => 'publish' ) ) );
	assertSame( 403, $publish['status'] );
	assertSame( 'publish_denied', $publish['error']['code'] );
	assertSame( 'pending', ( new Posts() )->get( 101 )['post_status'] );

	$future = postAction( $database, '/api/action/post/update-status', 7, array( 'post' => array( 'ID' => '101', 'post_status' => 'future' ) ) );
	assertSame( 403, $future['status'] );
	assertSame( 'pending', ( new Posts() )->get( 101 )['post_status'] );

	$draft = postAction( $database, '/api/action/post/update-status', 7, array( 'post' => array( 'ID' => '101', 'post_status' => 'draft' ) ) );
	assertSame( 200, $draft['status'] );
	assertSame( 'draft', ( new Posts() )->get( 101 )['post_status'] );
} );

test( '状态动作：revision 禁止 future 定时发布，返回 422 且副本不变', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$created    = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed' ) ) );
	$revisionId = (int) $created['data']['ID'];

	foreach ( array( 7, 8 ) as $userId ) {
		$body = postAction(
			$database,
			'/api/action/post/update-status',
			$userId,
			array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'future' ) )
		);

		assertSame( 422, $body['status'], '作者与 editor 都应被同一条 422 拦住' );
		assertSame( 'validation_failed', $body['error']['code'] );
		assertTrue( isset( $body['error']['errors']['post_status'] ) );
	}

	assertSame( 'pending', ( new Posts() )->get( $revisionId )['post_status'] );
	assertSame( 'Live', ( new Posts() )->get( 101 )['post_title'] );
	assertSame( 'publish', ( new Posts() )->get( 101 )['post_status'] );
} );

test( '编辑也不能通过 insert 把 revision 改成 future', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$created    = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed' ) ) );
	$revisionId = (int) $created['data']['ID'];

	$body = postAction(
		$database,
		'/api/action/post/insert',
		8,
		array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'future', 'post_title' => 'Sneaky' ) )
	);

	assertSame( 422, $body['status'] );
	assertSame( 'validation_failed', $body['error']['code'] );
	assertTrue( isset( $body['error']['errors']['post_status'] ) );
	assertSame( 'pending', ( new Posts() )->get( $revisionId )['post_status'] );
	assertSame( 'Changed', ( new Posts() )->get( $revisionId )['post_title'] );
	assertSame( 'Live', ( new Posts() )->get( 101 )['post_title'] );
} );

test( '状态动作：编辑可发布他人待审内容，只改状态不动正文与 meta', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'editor' ), 8 => array( 'author' ) ),
		array( array( 'ID' => 102, 'post_title' => 'Theirs', 'post_content' => 'Body', 'post_author' => 8, 'post_status' => 'pending', 'post_type' => 'post' ) )
	);
	( new PostMeta() )->setValue( 102, 'views', '9' );

	$body = postAction( $database, '/api/action/post/update-status', 7, array( 'post' => array( 'ID' => '102', 'post_status' => 'publish' ) ) );

	assertSame( 200, $body['status'] );
	assertSame( 'publish', $body['data']['post_status'] );
	$post = ( new Posts() )->get( 102 );
	assertSame( 'publish', $post['post_status'] );
	assertSame( 'Theirs', $post['post_title'] );
	assertSame( 'Body', $post['post_content'] );
	assertSame( '9', ( new PostMeta() )->getValue( 102, 'views' ) );
	assertSame( true, $post['post_modified'] !== '' );
} );

test( '状态动作：主题新增的公开状态自动进发布态，作者不能绕过审核写入', function (): void {
	$level    = error_reporting( 0 );
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Mine', 'post_author' => 7, 'post_status' => 'pending', 'post_type' => 'post' ) )
	);

	$add = static function ( array $statuses ): array {
		$statuses['closed'] = array(
			'label'    => 'Closed',
			'public'   => true,
			'writable' => true,
		);

		return $statuses;
	};
	add_filter( 'wkr_post_statuses', $add );
	PostStatuses::reset();

	try {
		assertSame( array( 'publish', 'future', 'closed' ), PostStatuses::getPublicationNames() );

		$denied = postAction( $database, '/api/action/post/update-status', 7, array( 'post' => array( 'ID' => '101', 'post_status' => 'closed' ) ) );
		assertSame( 403, $denied['status'] );
		assertSame( 'publish_denied', $denied['error']['code'] );

		$approved = postAction( $database, '/api/action/post/update-status', 8, array( 'post' => array( 'ID' => '101', 'post_status' => 'closed' ) ) );
		assertSame( 200, $approved['status'] );

		$public = queryAction( $database, '/api/query/post', null, array( 'id' => '101' ) );
		assertSame( 200, $public['status'] );
		assertSame( 'closed', $public['data']['post_status'] );
	} finally {
		remove_filter( 'wkr_post_statuses', $add );
		PostStatuses::reset();
		error_reporting( $level );
	}
} );

test( '提交空 term 分区清空全部分类并回写计数', function (): void {
	$database   = postActionFixture( array( 7 => array( 'editor' ) ) );
	$categoryId = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'post_title' => 'With Term' ),
			'term' => array( 'category' => array( $categoryId ) ),
		)
	);
	assertSame( 200, $created['status'] );
	$postId = (int) $created['data']['ID'];
	assertSame( 1, count( ( new TermRelationships() )->select( array( 'object_id' => $postId ) ) ) );
	assertSame( 1, (int) ( new TermTaxonomy() )->get( $categoryId )['count'] );

	// 前端取消全部分类后提交 term: {}，空分区须透传到 Service 才会清空关联。
	$cleared = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'ID' => $postId, 'post_title' => 'No Term' ),
			'term' => array(),
		)
	);
	assertSame( 200, $cleared['status'] );
	assertSame( array(), ( new TermRelationships() )->select( array( 'object_id' => $postId ) ) );
	assertSame( 0, (int) ( new TermTaxonomy() )->get( $categoryId )['count'] );
} );

test( '只提交 post 分区时保留已有分类', function (): void {
	$database   = postActionFixture( array( 7 => array( 'editor' ) ) );
	$categoryId = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'post_title' => 'With Term' ),
			'term' => array( 'category' => array( $categoryId ) ),
		)
	);
	$postId = (int) $created['data']['ID'];

	// 未提交 term 分区表示不动分类，不能因缺字段误清空。
	$updated = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array( 'post' => array( 'ID' => $postId, 'post_title' => 'Title Only' ) )
	);
	assertSame( 200, $updated['status'] );
	assertSame( 1, count( ( new TermRelationships() )->select( array( 'object_id' => $postId ) ) ) );
	assertSame( 1, (int) ( new TermTaxonomy() )->get( $categoryId )['count'] );
} );

test( '提交空 meta 分区不误删既有 meta', function (): void {
	$database = postActionFixture( array( 7 => array( 'editor' ) ) );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'post_title' => 'With Meta' ),
			'meta' => array( 'views' => 5 ),
		)
	);
	$postId = (int) $created['data']['ID'];
	assertSame( '5', ( new PostMeta() )->getValue( $postId, 'views' ) );

	// meta 为增量写入：空分区透传后不覆盖任何键，既有 meta 保留。
	$updated = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'ID' => $postId, 'post_title' => 'Still Meta' ),
			'meta' => array(),
		)
	);
	assertSame( 200, $updated['status'] );
	assertSame( '5', ( new PostMeta() )->getValue( $postId, 'views' ) );
} );

test( 'meta 键值为 null 删除指定独立键，不影响其余键与 wnd_meta 容器', function (): void {
	$database = postActionFixture( array( 7 => array( 'editor' ) ) );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'post_title' => 'With Meta' ),
			'meta' => array( 'views' => 5, 'rating' => 4 ),
		)
	);
	$postId = (int) $created['data']['ID'];
	update_post_meta( $postId, 'wnd_meta', array( '_thumbnail_id' => 55 ) );

	$updated = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'ID' => $postId, 'post_title' => 'Removed View' ),
			'meta' => array(
				'views'              => null,
				'_wp_page_template'  => 'page-custom.php',
				'wnd_meta'           => null,
			),
		)
	);
	assertSame( 200, $updated['status'] );
	assertSame( null, ( new PostMeta() )->getValue( $postId, 'views' ) );
	assertSame( 0, ( new PostMeta() )->row->count( array( 'post_id' => $postId, 'meta_key' => 'views' ) ) );
	assertSame( '4', ( new PostMeta() )->getValue( $postId, 'rating' ) );
	assertSame( 'page-custom.php', ( new PostMeta() )->getValue( $postId, '_wp_page_template' ) );
	assertSame( array( '_thumbnail_id' => 55 ), ( new PostMeta() )->getValue( $postId, 'wnd_meta' ) );
} );

test( '待审副本提交空分类，审核通过后原文分类被清空', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Published', 'post_content' => 'Body', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$categoryId = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );
	$database->connection()->insert( 'term_relationships', array( 'object_id' => 101, 'term_taxonomy_id' => $categoryId ) );
	( new TermTaxonomy() )->update( array( 'count' => 1 ), array( 'term_taxonomy_id' => $categoryId ) );

	$sourceId = 101;
	assertSame( 1, count( ( new TermRelationships() )->select( array( 'object_id' => $sourceId ) ) ) );

	// 作者改已发布内容落 pending 副本，空 term 分区须随副本透传（不提交 status 以避开发布门禁）。
	$pending = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'ID' => $sourceId, 'post_title' => 'Edited' ),
			'term' => array(),
		)
	);
	assertSame( 200, $pending['status'], '作者编辑已发布内容落副本' );
	$revisionId = (int) $pending['data']['ID'];
	assertSame( 'revision', ( new Posts() )->get( $revisionId )['post_type'] );
	assertSame( array(), ( new TermRelationships() )->select( array( 'object_id' => $revisionId ) ) );

	$approved = postAction(
		$database,
		'/api/action/post/update-status',
		8,
		array( 'post' => array( 'ID' => $revisionId, 'post_status' => 'publish' ) )
	);
	assertSame( 200, $approved['status'], 'editor 审核通过副本' );
	assertSame( array(), ( new TermRelationships() )->select( array( 'object_id' => $sourceId ) ) );
	assertSame( 0, (int) ( new TermTaxonomy() )->get( $categoryId )['count'] );
} );

test( 'post/insert 接收正文附件 ID 列表：不写入 post 表，原样保留供后期清理', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post'        => array( 'post_title' => 'With attachments' ),
			'attachments' => array( '11', '22', '33' ),
		)
	);
	assertSame( 200, $body['status'], '带 attachments 的写入正常完成' );

	$postId = (int) $body['data']['ID'];
	$row    = ( new Posts() )->get( $postId );
	assertTrue( $row !== null, '文章已写入' );
	assertFalse( array_key_exists( 'attachments', $row ), 'attachments 不写入 post 表' );
} );
