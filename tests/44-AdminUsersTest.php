<?php
declare( strict_types=1 );

use App\Api\Module\Admin\Users;
use App\Auth\Auth;
use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\DB\LoggedMedoo;
use App\DB\RequestRowCache;
use App\DB\Table\Wpdb;
use App\Frontend\DashboardMenu;
use App\Http\Request;
use App\Option\SiteOptions;
use App\Router;

/**
 * 管理员用户列表：query/admin/users 的角色/状态/统计聚合与排序，
 * action/admin/update-user-status 的封禁写动作，以及 Users 模块的菜单与鉴权。
 */

/**
 * 构造包含 users / usermeta / wnd_users / posts / options / wnd_attachments 的内存库夹具。
 *
 * @return array{0: Config, 1: Database, 2: Wpdb}
 */
function adminUsersFixture(): array {
	RequestRowCache::reset();
	\App\Cache\ObjectCache::resetRuntime();

	$values = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';
	$values['cache']['enabled'] = false;

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );

	$database = new Database( $config );
	$medoo    = $database->connection();

	$wpdb            = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	$GLOBALS['wpdb'] = $wpdb;
	wp_cache_flush_runtime();
	RequestRowCache::reset();

	$medoo->exec( 'CREATE TABLE wp_users (
		ID INTEGER PRIMARY KEY, user_login TEXT DEFAULT "", user_nicename TEXT DEFAULT "",
		user_email TEXT DEFAULT "", user_url TEXT DEFAULT "", user_registered TEXT DEFAULT "",
		user_pass TEXT DEFAULT "", user_activation_key TEXT DEFAULT "", display_name TEXT DEFAULT ""
	)' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_users (
		ID INTEGER PRIMARY KEY, user_id INTEGER, balance TEXT DEFAULT "0", expense TEXT DEFAULT "0",
		last_login INTEGER DEFAULT 0, login_count INTEGER DEFAULT 0, last_recall INTEGER DEFAULT 0, client_ip TEXT DEFAULT ""
	)' );
	$medoo->exec( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_author INTEGER, post_title TEXT DEFAULT "", post_status TEXT DEFAULT "publish" )' );
	$medoo->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_attachments ( ID INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER, file_path TEXT, mime_type TEXT, meta_key TEXT, created_at INTEGER )' );

	$users = array(
		array( 'ID' => 90, 'user_login' => 'root', 'user_email' => 'root@example.com', 'user_registered' => '2026-01-01 00:00:00', 'display_name' => 'Root' ),
		array( 'ID' => 7, 'user_login' => 'alice', 'user_email' => 'alice@example.com', 'user_registered' => '2026-03-01 00:00:00', 'display_name' => 'Alice' ),
		array( 'ID' => 8, 'user_login' => 'bob', 'user_email' => 'bob@example.com', 'user_registered' => '2026-02-02 00:00:00', 'display_name' => 'Bob' ),
		array( 'ID' => 9, 'user_login' => 'carol', 'user_email' => 'carol@example.com', 'user_registered' => '2026-04-01 00:00:00', 'display_name' => 'Carol' ),
	);
	foreach ( $users as $user ) {
		$medoo->insert( 'users', $user );
	}

	$metas = array(
		array( 90, 'wp_capabilities', array( 'administrator' => true ) ),
		array( 7, 'wp_capabilities', array( 'author' => true ) ),
		array( 8, 'wp_capabilities', array( 'editor' => true ) ),
		array( 8, 'status', 'banned' ),
		array( 9, 'wp_capabilities', array( 'author' => true ) ),
	);
	foreach ( $metas as $meta ) {
		$medoo->insert( 'usermeta', array(
			'user_id'    => $meta[0],
			'meta_key'   => $meta[1],
			'meta_value' => is_array( $meta[2] ) ? serialize( $meta[2] ) : $meta[2],
		) );
	}

	$stats = array(
		array( 7, '88.50', 12, 1700000000, '1.2.3.4' ),
		array( 8, '0.00', 3, 1600000000, '5.6.7.8' ),
		array( 9, '10.00', 20, 1800000000, '9.9.9.9' ),
	);
	foreach ( $stats as $stat ) {
		$medoo->insert( 'wnd_users', array(
			'user_id' => $stat[0], 'balance' => $stat[1], 'login_count' => $stat[2],
			'last_login' => $stat[3], 'client_ip' => $stat[4],
		) );
	}

	// alice 两篇、bob 一篇，用于文章数排序。
	foreach ( array( 1 => 7, 2 => 7, 3 => 8 ) as $postId => $author ) {
		$medoo->insert( 'posts', array( 'ID' => $postId, 'post_author' => $author ) );
	}

	return array( $config, $database, $wpdb );
}

/**
 * 以管理员身份 dispatch 查询接口。
 *
 * @return array<string, mixed> 响应信封
 */
function adminUsersQuery( array $fixture, array $query = array(), ?int $asUserId = 90 ): array {
	$backupServer = $_SERVER;
	$backupGet    = $_GET;
	$backupCookie = $_COOKIE;

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = '/api/query/admin/users';
	unset( $_SERVER['CONTENT_TYPE'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_AUTHORIZATION'] );
	$_GET    = $query;
	$_COOKIE = array();
	if ( $asUserId !== null ) {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Token::signToken( $asUserId );
	}

	try {
		useConfig( $fixture[0] );
		$request = Request::fromGlobals();
		Auth::clearCurrentUser();
		Auth::resolveUser( $request, $fixture[1] );
		$response = ( new Router( $fixture[1] ) )->dispatch( $request );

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

/**
 * 以指定身份 dispatch 接口并返回原始响应体。
 *
 * @param array{0: Config, 1: Database, 2: Wpdb} $fixture 夹具
 * @param string                                 $uri     请求路径
 * @param array<string, mixed>                   $query   GET 参数
 * @param ?int                                   $asUserId 登录用户 ID，null 表示匿名
 * @return string 响应体
 */
function adminUsersApiBody( array $fixture, string $uri, array $query = array(), ?int $asUserId = 90 ): string {
	$backupServer = $_SERVER;
	$backupGet    = $_GET;
	$backupCookie = $_COOKIE;

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = $uri;
	unset( $_SERVER['CONTENT_TYPE'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_AUTHORIZATION'] );
	$_GET    = $query;
	$_COOKIE = array();
	if ( $asUserId !== null ) {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Token::signToken( $asUserId );
	}

	try {
		useConfig( $fixture[0] );
		$request = Request::fromGlobals();
		Auth::clearCurrentUser();
		Auth::resolveUser( $request, $fixture[1] );
		$response = ( new Router( $fixture[1] ) )->dispatch( $request );

		$level = error_reporting( 0 );
		ob_start();
		$response->send();
		$body = (string) ob_get_clean();
		error_reporting( $level );

		return $body;
	} finally {
		$_SERVER = $backupServer;
		$_GET    = $backupGet;
		$_COOKIE = $backupCookie;
	}
}

test( 'admin/users 查询：管理员拿到角色、状态与统计，meta 不外泄', static function (): void {
	$fixture = adminUsersFixture();
	$body    = adminUsersQuery( $fixture );

	assertSame( 200, $body['status'] );
	$items = $body['data']['items'];
	assertSame( array( 90, 9, 8, 7 ), array_map( static fn ( array $r ): int => (int) $r['ID'], $items ), '默认按 ID DESC' );

	$alice = null;
	foreach ( $items as $item ) {
		if ( (int) $item['ID'] === 7 ) {
			$alice = $item;
		}
	}
	assertTrue( is_array( $alice ) );
	assertSame( array( 'author' ), $alice['roles'] );
	assertSame( 'ok', $alice['status'] );
	assertSame( '88.50', $alice['wnd_user']['balance'] );
	assertSame( 12, $alice['wnd_user']['login_count'] );
	assertSame( 1700000000, $alice['wnd_user']['last_login'] );
	assertSame( '1.2.3.4', $alice['wnd_user']['client_ip'] );
	assertFalse( array_key_exists( 'meta', $alice ), 'meta 不对外暴露' );
	assertFalse( array_key_exists( 'user_pass', $alice ), '敏感列不外泄' );

	$bob = null;
	foreach ( $items as $item ) {
		if ( (int) $item['ID'] === 8 ) {
			$bob = $item;
		}
	}
	assertSame( 'banned', $bob['status'] );
} );

test( 'admin/users 查询：无统计行的用户给出零值', static function (): void {
	$fixture = adminUsersFixture();
	$fixture[2]->medoo()->delete( 'wnd_users', array( 'user_id' => 90 ) );

	$body = adminUsersQuery( $fixture );
	$root = null;
	foreach ( $body['data']['items'] as $item ) {
		if ( (int) $item['ID'] === 90 ) {
			$root = $item;
		}
	}
	assertSame( 0, $root['wnd_user']['balance'] );
	assertSame( 0, $root['wnd_user']['login_count'] );
	assertSame( '', $root['wnd_user']['client_ip'] );
} );

test( 'admin/users 查询：role 与状态筛选', static function (): void {
	$fixture = adminUsersFixture();

	$authors = adminUsersQuery( $fixture, array( 'role' => 'author' ) );
	assertSame( array( 9, 7 ), array_map( static fn ( array $r ): int => (int) $r['ID'], $authors['data']['items'] ) );

	$banned = adminUsersQuery( $fixture, array( '_meta_status' => 'banned' ) );
	assertSame( array( 8 ), array_map( static fn ( array $r ): int => (int) $r['ID'], $banned['data']['items'] ) );

	$badRole = adminUsersQuery( $fixture, array( 'role' => 'unknown' ) );
	assertSame( 400, $badRole['status'] );
} );

test( 'admin/users 查询：按文章数/登录次数/最近登录排序', static function (): void {
	$fixture = adminUsersFixture();

	$byPosts = adminUsersQuery( $fixture, array( 'orderby' => 'post_count' ) );
	$ids     = array_map( static fn ( array $r ): int => (int) $r['ID'], $byPosts['data']['items'] );
	assertSame( 7, $ids[0], 'alice 两篇文章排最前' );

	$byLogin = adminUsersQuery( $fixture, array( 'orderby' => 'login_count' ) );
	$ids     = array_map( static fn ( array $r ): int => (int) $r['ID'], $byLogin['data']['items'] );
	assertSame( 9, $ids[0], 'carol 登录 20 次排最前' );

	$byLast = adminUsersQuery( $fixture, array( 'orderby' => 'last_login' ) );
	$ids    = array_map( static fn ( array $r ): int => (int) $r['ID'], $byLast['data']['items'] );
	assertSame( 9, $ids[0], 'carol 最近登录时间戳最大' );
} );

test( 'admin/users 查询：匿名 401、非管理员 403', static function (): void {
	$fixture = adminUsersFixture();

	$anon = adminUsersQuery( $fixture, array(), null );
	assertSame( 401, $anon['status'] );

	$author = adminUsersQuery( $fixture, array(), 7 );
	assertSame( 403, $author['status'] );
} );

test( 'Users 模块：多级路径、模板、菜单与鉴权', static function (): void {
	assertSame( 'admin/users', Users::getModulePath() );

	$classes = DashboardMenu::coreClasses();
	assertTrue( in_array( Users::class, $classes, true ) );
	$item = Users::getMenuItem();
	assertSame( 'admin/users', $item['id'] );
	assertSame( 'admin', $item['role'] );

	$fixture = adminUsersFixture();
	$body    = adminUsersApiBody( $fixture, '/api/module/admin/users' );
	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, 'vue-users-app' ) );
	assertTrue( str_contains( $body, "wkr_query('admin/users'" ) );
	assertTrue( str_contains( $body, "ajax_modal('admin/user-status-form'" ) );

	$statusBody = adminUsersApiBody( $fixture, '/api/module/admin/user-status-form', array( 'user_id' => 8 ) );
	assertTrue( str_contains( $statusBody, '"status":200' ) );
	assertTrue( str_contains( $statusBody, "wkr_action('admin/update-user-status'" ) );
	$statusEnvelope = json_decode( $statusBody, true );
	assertTrue( str_contains( $statusEnvelope['data']['structure'], '"current_status":"banned"' ) );
} );

test( 'action/admin/update-user-status：封禁/解封写 status meta 并拒绝封禁管理员', static function (): void {
	$fixture = adminUsersFixture();

	$post = static function ( array $fixture, int $asUserId, array $user ): array {
		$backupServer = $_SERVER;
		$backupCookie = $_COOKIE;
		$backupPost   = $_POST;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/api/action/admin/update-user-status';
		unset( $_SERVER['CONTENT_TYPE'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'] );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Token::signToken( $asUserId );
		$_COOKIE = array();
		$_POST   = $user;

		try {
			useConfig( $fixture[0] );
			$request = Request::fromGlobals();
			Auth::clearCurrentUser();
			Auth::resolveUser( $request, $fixture[1] );
			$response = ( new Router( $fixture[1] ) )->dispatch( $request );

			$level = error_reporting( 0 );
			ob_start();
			$response->send();
			$raw = (string) ob_get_clean();
			error_reporting( $level );

			$decoded = json_decode( $raw, true );

			return is_array( $decoded ) ? $decoded : array();
		} finally {
			$_SERVER = $backupServer;
			$_COOKIE = $backupCookie;
			$_POST   = $backupPost;
		}
	};

	$ban = $post( $fixture, 90, array( 'user' => array( 'ID' => 7, 'status' => 'banned' ) ) );
	assertSame( 200, $ban['status'] );
	assertSame( 'banned', $fixture[2]->medoo()->get( 'usermeta', 'meta_value', array( 'user_id' => 7, 'meta_key' => 'status' ) ) );

	$unban = $post( $fixture, 90, array( 'user' => array( 'ID' => 7, 'status' => 'ok' ) ) );
	assertSame( 200, $unban['status'] );
	assertSame( 'ok', $fixture[2]->medoo()->get( 'usermeta', 'meta_value', array( 'user_id' => 7, 'meta_key' => 'status' ) ) );

	$self = $post( $fixture, 90, array( 'user' => array( 'ID' => 90, 'status' => 'banned' ) ) );
	assertSame( 400, $self['status'] );
	assertSame( 'cannot_ban_administrator', $self['error']['code'] );

	$bad = $post( $fixture, 90, array( 'user' => array( 'ID' => 7, 'status' => 'weird' ) ) );
	assertSame( 422, $bad['status'] );
} );

test( 'user/profile：管理员可读他人资料并平铺合并 wnd_users 信息', static function (): void {
	$fixture = adminUsersFixture();
	$body    = json_decode( adminUsersApiBody( $fixture, '/api/query/user/profile', array( 'id' => 7 ) ), true );
	assertSame( 200, $body['status'] );

	$profile = $body['data'];
	assertSame( 7, (int) $profile['ID'], 'wnd_users 的主键不能覆盖 users.ID' );
	assertSame( 'alice', $profile['user_login'] );
	assertSame( '88.50', $profile['balance'] );
	assertSame( 12, $profile['login_count'] );
	assertSame( 1700000000, $profile['last_login'] );
	assertSame( '1.2.3.4', $profile['client_ip'] );
	assertFalse( array_key_exists( 'user_id', $profile ) );
} );

test( 'user/profile：普通用户只能看自己，匿名 401、越权 403、非法 ID 400', static function (): void {
	$fixture = adminUsersFixture();

	$self = json_decode( adminUsersApiBody( $fixture, '/api/query/user/profile', array( 'id' => 7 ), 7 ), true );
	assertSame( 200, $self['status'] );
	assertSame( 12, $self['data']['login_count'] );

	$other = json_decode( adminUsersApiBody( $fixture, '/api/query/user/profile', array( 'id' => 9 ), 7 ), true );
	assertSame( 403, $other['status'] );

	$anon = json_decode( adminUsersApiBody( $fixture, '/api/query/user/profile', array( 'id' => 7 ), null ), true );
	assertSame( 401, $anon['status'] );

	$invalid = json_decode( adminUsersApiBody( $fixture, '/api/query/user/profile', array( 'id' => 'abc' ), 90 ), true );
	assertSame( 400, $invalid['status'] );
} );

test( 'user/profile：没有 wnd_users 行时仍返回用户基础资料', static function (): void {
	$fixture = adminUsersFixture();
	$body    = json_decode( adminUsersApiBody( $fixture, '/api/query/user/profile', array( 'id' => 90 ) ), true );
	assertSame( 200, $body['status'] );
	assertSame( 'root', $body['data']['user_login'] );
	assertFalse( array_key_exists( 'balance', $body['data'] ) );
	assertSame( '', $body['data']['avatar_url'] );
} );

test( 'user/profile：头像取 wnd_meta 的 avatar_url，wkr_get_profile 可改写结果', static function (): void {
	$fixture = adminUsersFixture();
	$fixture[2]->medoo()->insert( 'usermeta', array(
		'user_id'    => 7,
		'meta_key'   => 'wnd_meta',
		'meta_value' => serialize( array( 'avatar_url' => 'https://example.com/avatar.png' ) ),
	) );

	$onProfile = static function ( array $profile, int $userId ): array {
		$profile['hooked'] = $userId;

		return $profile;
	};
	add_filter( 'wkr_get_profile', $onProfile, 10, 2 );
	try {
		$body = json_decode( adminUsersApiBody( $fixture, '/api/query/user/profile', array( 'id' => 7 ), 7 ), true );
	} finally {
		remove_filter( 'wkr_get_profile', $onProfile, 10 );
	}

	assertSame( 200, $body['status'] );
	assertSame( 'https://example.com/avatar.png', $body['data']['avatar_url'] );
	assertSame( 7, $body['data']['hooked'] );
} );

test( 'wkr_get_avatar_url：全局函数按附件优先、第三方次之、默认兜底的顺序解析', static function (): void {
	$fixture = adminUsersFixture();
	$fixture[2]->medoo()->insert( 'wnd_attachments', array(
		'ID' => 55, 'user_id' => 7, 'file_path' => '2026/12/21/avatar.png',
	) );
	$fixture[2]->medoo()->insert( 'options', array(
		'option_name'  => 'wnd',
		'option_value' => serialize( array( 'default_avatar_url' => 'https://example.com/default.jpg' ) ),
	) );
	RequestRowCache::reset();
	SiteOptions::reset();
	$fixture[2]->medoo()->insert( 'usermeta', array(
		'user_id'    => 7,
		'meta_key'   => 'wnd_meta',
		'meta_value' => serialize( array( 'avatar' => 55, 'avatar_url' => 'https://example.com/social.png' ) ),
	) );

	assertSame( '/2026/12/21/avatar.png', wkr_get_avatar_url( 7 ) );

	$another = adminUsersFixture();
	$another[2]->medoo()->insert( 'options', array(
		'option_name'  => 'wnd',
		'option_value' => serialize( array( 'default_avatar_url' => 'https://example.com/default.jpg' ) ),
	) );
	RequestRowCache::reset();
	SiteOptions::reset();
	assertSame( 'https://example.com/default.jpg', wkr_get_avatar_url( 7 ) );
} );

test( 'user/profile：头像优先取 avatar 附件 URL，覆盖第三方 avatar_url', static function (): void {
	$fixture = adminUsersFixture();
	$fixture[2]->medoo()->insert( 'wnd_attachments', array(
		'ID' => 55, 'user_id' => 7, 'file_path' => '2026/12/21/avatar.png',
	) );
	$fixture[2]->medoo()->insert( 'usermeta', array(
		'user_id'    => 7,
		'meta_key'   => 'wnd_meta',
		'meta_value' => serialize( array(
			'avatar'     => 55,
			'avatar_url' => 'https://example.com/social.png',
		) ),
	) );

	$body = json_decode( adminUsersApiBody( $fixture, '/api/query/user/profile', array( 'id' => 7 ), 7 ), true );

	assertSame( 200, $body['status'] );
	assertSame( '/2026/12/21/avatar.png', $body['data']['avatar_url'] );
} );

test( 'user/profile：无自定义头像时回退 wnd 配置的默认头像', static function (): void {
	$fixture = adminUsersFixture();
	$fixture[2]->medoo()->insert( 'options', array(
		'option_name'  => 'wnd',
		'option_value' => serialize( array( 'default_avatar_url' => 'https://example.com/default.jpg' ) ),
	) );
	RequestRowCache::reset();
	SiteOptions::reset();

	$body = json_decode( adminUsersApiBody( $fixture, '/api/query/user/profile', array( 'id' => 7 ), 7 ), true );

	assertSame( 200, $body['status'] );
	assertSame( 'https://example.com/default.jpg', $body['data']['avatar_url'] );
} );

test( 'user/profile：avatar 附件不存在时回退默认头像，不读 avatar_url', static function (): void {
	$fixture = adminUsersFixture();
	$fixture[2]->medoo()->insert( 'usermeta', array(
		'user_id'    => 7,
		'meta_key'   => 'wnd_meta',
		'meta_value' => serialize( array(
			'avatar'     => 999,
			'avatar_url' => 'https://example.com/social.png',
		) ),
	) );
	$fixture[2]->medoo()->insert( 'options', array(
		'option_name'  => 'wnd',
		'option_value' => serialize( array( 'default_avatar_url' => 'https://example.com/default.jpg' ) ),
	) );
	RequestRowCache::reset();
	SiteOptions::reset();

	$body = json_decode( adminUsersApiBody( $fixture, '/api/query/user/profile', array( 'id' => 7 ), 7 ), true );

	assertSame( 200, $body['status'] );
	assertSame( 'https://example.com/default.jpg', $body['data']['avatar_url'] );
} );

/**
 * dispatch config 接口，GET 或 POST，返回响应信封。
 *
 * @param array{0: Config, 1: Database, 2: Wpdb} $fixture   夹具
 * @param string                                 $uri       请求路径
 * @param string                                 $method    请求方法
 * @param array<string, mixed>                   $body      请求体
 * @param ?int                                   $asUserId  登录用户 ID，null 为匿名
 * @return array<string, mixed> 响应信封
 */
function configApiBody( array $fixture, string $uri, string $method = 'GET', array $body = array(), ?int $asUserId = 90 ): array {
	$backupServer = $_SERVER;
	$backupCookie = $_COOKIE;
	$backupGet    = $_GET;
	$backupPost   = $_POST;

	$_SERVER['REQUEST_METHOD'] = $method;
	$_SERVER['REQUEST_URI']    = $uri;
	unset( $_SERVER['CONTENT_TYPE'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_AUTHORIZATION'] );
	$_COOKIE = array();
	$_GET    = array();
	$_POST   = $body;
	if ( $asUserId !== null ) {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Token::signToken( $asUserId );
	}

	try {
		useConfig( $fixture[0] );
		$request = Request::fromGlobals();
		Auth::clearCurrentUser();
		Auth::resolveUser( $request, $fixture[1] );
		$response = ( new Router( $fixture[1] ) )->dispatch( $request );

		$level = error_reporting( 0 );
		ob_start();
		$response->send();
		$raw = (string) ob_get_clean();
		error_reporting( $level );

		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : array();
	} finally {
		$_SERVER = $backupServer;
		$_COOKIE = $backupCookie;
		$_GET    = $backupGet;
		$_POST   = $backupPost;
	}
}

test( 'config 接口：管理员读写配置，非管理员与匿名被拒', static function (): void {
	$fixture = adminUsersFixture();
	$fixture[2]->medoo()->insert( 'options', array(
		'option_name'  => 'wnd',
		'option_value' => serialize( array( 'front_page' => 'home' ) ),
		'autoload'     => 'yes',
	) );

	$read = configApiBody( $fixture, '/api/query/admin/config' );
	assertSame( 200, $read['status'] );
	assertSame( array( 'front_page' => 'home' ), $read['data'] );

	$forbidden = configApiBody( $fixture, '/api/query/admin/config', 'GET', array(), 7 );
	assertSame( 403, $forbidden['status'] );

	$anonymous = configApiBody( $fixture, '/api/query/admin/config', 'GET', array(), null );
	assertSame( 401, $anonymous['status'] );

	$write = configApiBody( $fixture, '/api/action/admin/update-config', 'POST', array(
		'config' => array( 'front_page' => 'blog' ),
	) );
	assertSame( 200, $write['status'] );
	assertSame( array( 'front_page' => 'blog' ), $write['data']['config'] );
	assertSame( array( 'front_page' => 'blog' ), wkr_get_config() );

	$invalid = configApiBody( $fixture, '/api/action/admin/update-config', 'POST', array() );
	assertSame( 422, $invalid['status'] );
} );

test( 'config 写入后同请求内站点配置复位，后续读取拿到新值', static function (): void {
	$fixture = adminUsersFixture();
	$fixture[2]->medoo()->insert( 'options', array(
		'option_name'  => 'wnd',
		'option_value' => serialize( array( 'default_avatar_url' => 'https://example.com/old.jpg' ) ),
		'autoload'     => 'yes',
	) );
	SiteOptions::reset();
	assertSame( 'https://example.com/old.jpg', SiteOptions::getDefaultAvatarUrl() );

	$write = configApiBody( $fixture, '/api/action/admin/update-config', 'POST', array(
		'config' => array( 'default_avatar_url' => 'https://example.com/new.jpg' ),
	) );
	assertSame( 200, $write['status'] );
	assertSame( 'https://example.com/new.jpg', SiteOptions::getDefaultAvatarUrl() );
} );
