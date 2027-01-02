<?php
declare( strict_types=1 );

use App\Api\Module\Admin\TermForm;
use App\Api\Module\Admin\Terms as TermsModule;
use App\Auth\Auth;
use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\DB\Table\TermMeta;
use App\DB\Table\TermRelationships;
use App\DB\Table\Terms;
use App\DB\Table\TermTaxonomy;
use App\DB\Table\Wpdb;
use App\Frontend\DashboardMenu;
use App\Http\Request;
use App\Router;
use App\Service\TermHierarchy;
use App\Service\TermService;

/**
 * 管理端分类项管理：query/admin/terms、query/admin/term-options、
 * action/admin/insert-term|update-term|delete-term 与 admin/terms、admin/term-form 模块。
 */

/**
 * 构造含管理员、作者与层级/非层级分类项的内存库夹具。
 *
 * @return array{0: Config, 1: Database, 2: Wpdb}
 */
function termMgmtFixture(): array {
	resetCacheState();
	\App\Cache\ObjectCache::resetRuntime();

	$values = fixtureConfig();
	$values['db']['type']       = 'sqlite';
	$values['db']['database']   = ':memory:';
	$values['cache']['enabled'] = false;

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );

	$database = new Database( $config );
	$medoo    = $database->connection();

	$wpdb            = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	$GLOBALS['wpdb'] = $wpdb;
	wp_cache_flush_runtime();
	resetCacheState();

	$medoo->exec( 'CREATE TABLE wp_users (
		ID INTEGER PRIMARY KEY, user_login TEXT DEFAULT "", user_nicename TEXT DEFAULT "",
		user_email TEXT DEFAULT "", user_url TEXT DEFAULT "", user_registered TEXT DEFAULT "",
		user_pass TEXT DEFAULT "", user_activation_key TEXT DEFAULT "", user_status INTEGER DEFAULT 0, display_name TEXT DEFAULT ""
	)' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_terms ( term_id INTEGER PRIMARY KEY, name TEXT, slug TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_term_taxonomy (
		term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT,
		description TEXT DEFAULT "", parent INTEGER DEFAULT 0, count INTEGER DEFAULT 0
	)' );
	$medoo->exec( 'CREATE TABLE wp_term_relationships ( object_id INTEGER, term_taxonomy_id INTEGER, PRIMARY KEY ( object_id, term_taxonomy_id ) )' );
	$medoo->exec( 'CREATE TABLE wp_termmeta ( meta_id INTEGER PRIMARY KEY AUTOINCREMENT, term_id INTEGER, meta_key TEXT, meta_value TEXT )' );

	$medoo->insert( 'users', array( 'ID' => 90, 'user_login' => 'root', 'user_email' => 'root@example.com' ) );
	$medoo->insert( 'users', array( 'ID' => 7, 'user_login' => 'alice', 'user_email' => 'alice@example.com' ) );
	$medoo->insert( 'usermeta', array( 'user_id' => 90, 'meta_key' => 'wp_capabilities', 'meta_value' => serialize( array( 'administrator' => true ) ) ) );
	$medoo->insert( 'usermeta', array( 'user_id' => 7, 'meta_key' => 'wp_capabilities', 'meta_value' => serialize( array( 'author' => true ) ) ) );

	$terms = array(
		array( 10, 'Music', 'music' ),
		array( 11, 'Jazz', 'jazz' ),
		array( 12, 'Bebop', 'bebop' ),
		array( 13, 'Rock', 'rock' ),
		array( 20, 'Featured', 'featured' ),
	);
	foreach ( $terms as $term ) {
		$medoo->insert( 'terms', array( 'term_id' => $term[0], 'name' => $term[1], 'slug' => $term[2] ) );
	}

	$relations = array(
		array( 100, 10, 'category', 0, 2 ),
		array( 101, 11, 'category', 10, 1 ),
		array( 102, 12, 'category', 11, 0 ),
		array( 103, 13, 'category', 0, 1 ),
		array( 200, 20, 'post_tag', 0, 3 ),
	);
	foreach ( $relations as $relation ) {
		$medoo->insert( 'term_taxonomy', array(
			'term_taxonomy_id' => $relation[0],
			'term_id'          => $relation[1],
			'taxonomy'         => $relation[2],
			'parent'           => $relation[3],
			'count'            => $relation[4],
		) );
	}
	$medoo->insert( 'term_relationships', array( 'object_id' => 1, 'term_taxonomy_id' => 101 ) );
	$medoo->insert( 'termmeta', array( 'term_id' => 10, 'meta_key' => 'icon', 'meta_value' => 'music' ) );
	$medoo->insert( 'termmeta', array( 'term_id' => 11, 'meta_key' => 'icon', 'meta_value' => 'note' ) );

	return array( $config, $database, $wpdb );
}

/**
 * 以指定身份 dispatch 一个接口并返回响应信封。
 *
 * @param array{0: Config, 1: Database, 2: Wpdb} $fixture   夹具
 * @param string                                 $method    HTTP 方法
 * @param string                                 $uri       请求路径
 * @param array<string, mixed>                   $params    请求参数
 * @param ?int                                   $asUserId  登录用户 ID，null 表示匿名
 * @return array<string, mixed> 响应信封
 */
function termMgmtApi( array $fixture, string $method, string $uri, array $params = array(), ?int $asUserId = 90 ): array {
	$backupServer = $_SERVER;
	$backupGet    = $_GET;
	$backupPost   = $_POST;
	$backupCookie = $_COOKIE;

	$_SERVER['REQUEST_METHOD'] = $method;
	$_SERVER['REQUEST_URI']    = $uri;
	unset( $_SERVER['CONTENT_TYPE'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_AUTHORIZATION'] );
	$_GET    = array();
	$_POST   = array();
	$_COOKIE = array();
	if ( $method === 'GET' ) {
		$_GET = $params;
	} else {
		$_POST = $params;
	}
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
		$_POST   = $backupPost;
		$_COOKIE = $backupCookie;
	}
}

test( 'query/admin/terms：层级分类按父子顺序输出 depth，支持搜索、分页与分类法切换', static function (): void {
	$fixture = termMgmtFixture();
	$body    = termMgmtApi( $fixture, 'GET', '/api/query/admin/terms', array( 'taxonomy' => 'category' ) );

	assertSame( 200, $body['status'] );
	assertSame( 'category', $body['data']['taxonomy'] );
	assertTrue( $body['data']['hierarchical'] );
	assertSame( 4, $body['data']['total'] );
	assertSame( array( 'Music', 'Jazz', 'Bebop', 'Rock' ), array_column( $body['data']['items'], 'name' ) );
	assertSame( array( 0, 1, 2, 0 ), array_column( $body['data']['items'], 'depth' ) );

	$paged = termMgmtApi( $fixture, 'GET', '/api/query/admin/terms', array(
		'taxonomy' => 'category',
		'number'   => 2,
		'paged'    => 2,
	) );
	assertSame( array( 'Bebop', 'Rock' ), array_column( $paged['data']['items'], 'name' ) );
	assertFalse( $paged['data']['has_more'] );

	$search = termMgmtApi( $fixture, 'GET', '/api/query/admin/terms', array(
		'taxonomy' => 'category',
		'search'   => 'bebop',
	) );
	assertSame( array( 'Bebop' ), array_column( $search['data']['items'], 'name' ) );
	assertSame( 0, $search['data']['items'][0]['depth'], '搜索时平铺输出' );

	$tag = termMgmtApi( $fixture, 'GET', '/api/query/admin/terms', array( 'taxonomy' => 'post_tag' ) );
	assertSame( array( 'Featured' ), array_column( $tag['data']['items'], 'name' ) );
	assertFalse( $tag['data']['hierarchical'] );
} );

test( 'query/admin/terms：匿名 401、非管理员 403、未知分类法与非法分页 400', static function (): void {
	$fixture = termMgmtFixture();

	assertSame( 401, termMgmtApi( $fixture, 'GET', '/api/query/admin/terms', array( 'taxonomy' => 'category' ), null )['status'] );
	assertSame( 403, termMgmtApi( $fixture, 'GET', '/api/query/admin/terms', array( 'taxonomy' => 'category' ), 7 )['status'] );
	assertSame( 400, termMgmtApi( $fixture, 'GET', '/api/query/admin/terms', array( 'taxonomy' => 'unknown' ) )['status'] );
	assertSame( 400, termMgmtApi( $fixture, 'GET', '/api/query/admin/terms', array( 'taxonomy' => 'category', 'paged' => 'x' ) )['status'] );
	assertSame( 400, termMgmtApi( $fixture, 'GET', '/api/query/admin/terms', array( 'taxonomy' => 'category', 'number' => 101 ) )['status'] );
} );

test( 'query/admin/term-options：层级下拉支持 exclude_tree 排除自身及后代，非层级返回空', static function (): void {
	$fixture = termMgmtFixture();
	$body    = termMgmtApi( $fixture, 'GET', '/api/query/admin/term-options', array( 'taxonomy' => 'category' ) );

	assertSame( 200, $body['status'] );
	assertSame( array( 10, 11, 12, 13 ), array_column( $body['data']['options'], 'term_id' ) );
	assertSame( array( 0, 1, 2, 0 ), array_column( $body['data']['options'], 'depth' ) );
	assertSame( array( 100, 101, 102, 103 ), array_column( $body['data']['options'], 'term_taxonomy_id' ) );

	$excluded = termMgmtApi( $fixture, 'GET', '/api/query/admin/term-options', array(
		'taxonomy'     => 'category',
		'exclude_tree' => 11,
	) );
	assertSame( array( 10, 13 ), array_column( $excluded['data']['options'], 'term_id' ), '排除 Jazz 及其子项 Bebop' );

	$flat = termMgmtApi( $fixture, 'GET', '/api/query/admin/term-options', array( 'taxonomy' => 'post_tag' ) );
	assertSame( array(), $flat['data']['options'] );

	assertSame( 401, termMgmtApi( $fixture, 'GET', '/api/query/admin/term-options', array( 'taxonomy' => 'category' ), null )['status'] );
	assertSame( 403, termMgmtApi( $fixture, 'GET', '/api/query/admin/term-options', array( 'taxonomy' => 'category' ), 7 )['status'] );
	assertSame( 400, termMgmtApi( $fixture, 'GET', '/api/query/admin/term-options', array( 'taxonomy' => 'category', 'exclude_tree' => 'x' ) )['status'] );
} );

test( 'action/admin/insert-term：新建支持 parent，拒绝非法父级与非层级分类的 parent', static function (): void {
	$fixture = termMgmtFixture();
	$body    = termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'category', 'name' => 'Fusion', 'parent' => 10, 'description' => ' Style ' ),
	) );

	assertSame( 200, $body['status'] );
	$newId = (int) $body['data']['term_taxonomy_id'];
	assertSame( (int) ( new TermTaxonomy() )->get( $newId )['term_id'], $body['data']['term_id'], '响应带 term_id' );
	assertSame( 'fusion', $body['data']['slug'], '响应带落库后的最终 slug' );
	assertSame( 10, ( new TermTaxonomy() )->get( $newId )['parent'] );
	assertSame( 'Style', ( new TermTaxonomy() )->get( $newId )['description'] );

	$orphan = termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'category', 'name' => 'Orphan', 'parent' => 999 ),
	) );
	assertSame( 400, $orphan['status'] );
	assertSame( 'parent_not_found', $orphan['error']['code'] );
	$flatParent = termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'post_tag', 'name' => 'Bad Tag', 'parent' => 10 ),
	) );
	assertSame( 400, $flatParent['status'] );
	assertSame( 'parent_not_allowed', $flatParent['error']['code'] );
	assertSame( 422, termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'category', 'name' => 'Bad Parent', 'parent' => 'abc' ),
	) )['status'] );
	assertSame( 401, termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'category', 'name' => 'Anon' ),
	), null )['status'] );
	assertSame( 403, termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'category', 'name' => 'Author' ),
	), 7 )['status'] );
	assertSame( 422, termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'category' ),
	) )['status'] );

	// 服务裁决直接映射为 422：同层级重名 term_exists、名称超列宽 validation_failed，errors 定位到字段。
	$duplicate = termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'category', 'name' => 'Music' ),
	) );
	assertSame( 422, $duplicate['status'] );
	assertSame( 'term_exists', $duplicate['error']['code'] );
	assertSame( array( 'name' ), array_keys( $duplicate['error']['errors'] ) );

	$tooLong = termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'category', 'name' => str_repeat( 'a', 201 ) ),
	) );
	assertSame( 422, $tooLong['status'] );
	assertSame( 'validation_failed', $tooLong['error']['code'] );
	assertSame( array( 'name' ), array_keys( $tooLong['error']['errors'] ) );

	assertSame( 6, ( new TermTaxonomy() )->count(), '失败请求不写入关联行' );

	// slug 撞车自动追加后缀时，响应给出最终写入的 slug。
	$suffixed = termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'post_tag', 'name' => 'Featured Two', 'slug' => 'featured' ),
	) );
	assertSame( 200, $suffixed['status'] );
	assertSame( 'featured-2', $suffixed['data']['slug'] );
	assertSame( 7, ( new TermTaxonomy() )->count() );
} );

test( 'action/admin/update-term：编辑 parent 支持换父与置顶，拒绝层级环', static function (): void {
	$fixture = termMgmtFixture();

	// Music(10) ← Jazz(11) ← Bebop(12)：把 Music 挂到 Bebop 下会形成环。
	$cycle = termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 100, 'parent' => 12 ),
	) );
	assertSame( 400, $cycle['status'], '不得把父级设为自己的后代' );
	assertSame( 'parent_cycle', $cycle['error']['code'] );
	assertSame( 0, ( new TermTaxonomy() )->get( 100 )['parent'] );

	$body = termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 102, 'parent' => 13 ),
	) );
	assertSame( 200, $body['status'] );
	assertSame( 12, $body['data']['term_id'], '响应带 term_id' );
	assertSame( 'bebop', $body['data']['slug'], '未改 slug 时响应回显当前最终 slug' );
	assertSame( 13, ( new TermTaxonomy() )->get( 102 )['parent'] );

	assertSame( 200, termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 102, 'parent' => 0 ),
	) )['status'] );
	assertSame( 0, ( new TermTaxonomy() )->get( 102 )['parent'] );

	// taxonomy 不可通过更新迁移；编辑表单原样回传同值按未改处理。
	$migrate = termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 102, 'taxonomy' => 'post_tag' ),
	) );
	assertSame( 400, $migrate['status'] );
	assertSame( 'cannot_change_taxonomy', $migrate['error']['code'] );
	assertSame( 'category', (string) ( new TermTaxonomy() )->get( 102 )['taxonomy'] );

	// 显式改 slug 撞到同分类法其它项返回 422，errors 指向 slug 字段且原值不变。
	$slugConflict = termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 102, 'slug' => 'music' ),
	) );
	assertSame( 422, $slugConflict['status'] );
	assertSame( 'duplicate_term_slug', $slugConflict['error']['code'] );
	assertSame( array( 'slug' ), array_keys( $slugConflict['error']['errors'] ) );
	assertSame( 'bebop', (string) ( new Terms() )->get( 12 )['slug'] );
	$renamed = termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 102, 'taxonomy' => 'category', 'name' => 'Bebop', 'slug' => 'Bebop Live' ),
	) );
	assertSame( 200, $renamed['status'] );
	assertSame( 'Bebop', (string) ( new Terms() )->get( 12 )['name'] );
	assertSame( 'bebop-live', $renamed['data']['slug'], '更新响应给出清洗后的最终 slug' );
	assertSame( 12, $renamed['data']['term_id'] );

	// 改名撞同父级已有名称返回 422，errors 指向 name 字段且原名称不变。
	$nameConflict = termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 102, 'name' => 'rock', 'slug' => 'bebop-live' ),
	) );
	assertSame( 422, $nameConflict['status'] );
	assertSame( 'term_exists', $nameConflict['error']['code'] );
	assertSame( array( 'name' ), array_keys( $nameConflict['error']['errors'] ) );
	assertSame( 'Bebop', (string) ( new Terms() )->get( 12 )['name'] );

	// 同名并列项（显式独立 slug）编辑表单原样回传 name/parent 时正常保存，不被另一个同名项挡住。
	$sibling = termMgmtApi( $fixture, 'POST', '/api/action/admin/insert-term', array(
		'term' => array( 'taxonomy' => 'category', 'name' => 'Music', 'slug' => 'music-extra', 'parent' => 0 ),
	) );
	assertSame( 200, $sibling['status'] );
	$siblingId = (int) $sibling['data']['term_taxonomy_id'];
	$saved     = termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array(
			'term_taxonomy_id' => $siblingId,
			'taxonomy'         => 'category',
			'name'             => 'Music',
			'slug'             => 'music-extra',
			'parent'           => 0,
			'description'      => 'Edited',
		),
	) );
	assertSame( 200, $saved['status'] );
	assertSame( 'Edited', ( new TermTaxonomy() )->get( $siblingId )['description'] );

	assertSame( 422, termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 102, 'parent' => 'bad' ),
	) )['status'] );

	// parent 只认整数，小数与科学计数按格式错误拒绝，不被截成其它父项。
	foreach ( array( '1.5', '1e2' ) as $badParent ) {
		assertSame( 422, termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
			'term' => array( 'term_taxonomy_id' => 102, 'parent' => $badParent ),
		) )['status'] );
	}
	assertSame( 0, (int) ( new TermTaxonomy() )->get( 102 )['parent'], '非法 parent 不改动父级' );
	$missing = termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 999, 'name' => 'Missing' ),
	) );
	assertSame( 400, $missing['status'] );
	assertSame( 'term_not_found', $missing['error']['code'] );
	assertSame( 401, termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 102, 'name' => 'Anon' ),
	), null )['status'] );
	assertSame( 403, termMgmtApi( $fixture, 'POST', '/api/action/admin/update-term', array(
		'term' => array( 'term_taxonomy_id' => 102, 'name' => 'Author' ),
	), 7 )['status'] );
} );

test( 'action/admin/delete-term：删除父项时子项上移一级并清理关联', static function (): void {
	$fixture = termMgmtFixture();
	$body    = termMgmtApi( $fixture, 'POST', '/api/action/admin/delete-term', array(
		'term' => array( 'term_taxonomy_id' => 101 ),
	) );

	assertSame( 200, $body['status'] );
	assertSame( null, ( new TermTaxonomy() )->get( 101 ) );
	assertSame( null, ( new Terms() )->get( 11 ) );
	assertSame( array(), ( new TermMeta() )->row->select( array( 'term_id' => 11 ) ), 'term 行删除时一并清掉 termmeta' );
	assertSame( 1, count( ( new TermMeta() )->row->select( array( 'term_id' => 10 ) ) ), '其它 term 的 termmeta 不受影响' );
	assertSame( 10, ( new TermTaxonomy() )->get( 102 )['parent'], 'Bebop 上移到 Music 下' );
	assertSame( array(), ( new TermRelationships() )->select( array( 'term_taxonomy_id' => 101 ) ) );

	assertSame( 422, termMgmtApi( $fixture, 'POST', '/api/action/admin/delete-term', array(
		'term' => array(),
	) )['status'] );
	$missing = termMgmtApi( $fixture, 'POST', '/api/action/admin/delete-term', array(
		'term' => array( 'term_taxonomy_id' => 999 ),
	) );
	assertSame( 400, $missing['status'] );
	assertSame( 'term_not_found', $missing['error']['code'] );
	assertSame( 401, termMgmtApi( $fixture, 'POST', '/api/action/admin/delete-term', array(
		'term' => array( 'term_taxonomy_id' => 102 ),
	), null )['status'] );
	assertSame( 403, termMgmtApi( $fixture, 'POST', '/api/action/admin/delete-term', array(
		'term' => array( 'term_taxonomy_id' => 102 ),
	), 7 )['status'] );
} );

test( 'TermService 写删中途失败整段回滚，不留孤儿 term 与半更新状态', static function (): void {
	$fixture = termMgmtFixture();
	$medoo   = $fixture[1]->connection();

	// 建：terms 行写入后 term_taxonomy 写入失败，已插入的 term 行随事务回滚。
	$medoo->exec( "CREATE TRIGGER fail_tt_insert BEFORE INSERT ON wp_term_taxonomy BEGIN SELECT RAISE(ABORT, 'term taxonomy insert failed'); END" );
	assertThrows( PDOException::class, static function (): void {
		( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'Rollback' ) );
	} );
	$medoo->exec( 'DROP TRIGGER fail_tt_insert' );
	assertSame( null, ( new Terms() )->getBy( 'name', 'Rollback' ), 'taxonomy 写入失败回滚已插入的 term 行' );
	assertFalse( $medoo->inTransaction(), '失败后事务已收尾' );

	// 改：term_taxonomy 更新后 terms 更新失败，已改的 description 随事务回滚。
	$medoo->exec( 'CREATE TRIGGER fail_term_update BEFORE UPDATE ON wp_terms WHEN OLD.term_id = 12 BEGIN SELECT RAISE(ABORT, \'term update failed\'); END' );
	assertThrows( PDOException::class, static function (): void {
		( new TermService() )->update(
			102,
			array( 'name' => 'New Bebop', 'description' => 'changed' )
		);
	} );
	$medoo->exec( 'DROP TRIGGER fail_term_update' );
	assertSame( '', (string) ( new TermTaxonomy() )->get( 102 )['description'], 'terms 写入失败回滚已改的 description' );
	assertSame( 'Bebop', (string) ( new Terms() )->get( 12 )['name'] );

	// 删：关联与 taxonomy 行已删后 terms 写入失败，子项重挂与关联清理全部回滚。
	$medoo->exec( 'CREATE TRIGGER fail_term_delete BEFORE DELETE ON wp_terms WHEN OLD.term_id = 11 BEGIN SELECT RAISE(ABORT, \'term delete failed\'); END' );
	assertThrows( PDOException::class, static function (): void {
		( new TermService() )->delete( 101 );
	} );
	$medoo->exec( 'DROP TRIGGER fail_term_delete' );
	assertTrue( ( new TermTaxonomy() )->get( 101 ) !== null, 'term_taxonomy 行回滚恢复' );
	assertSame( 11, (int) ( new TermTaxonomy() )->get( 102 )['parent'], '子项上移随事务回滚' );
	assertTrue( ( new Terms() )->get( 11 ) !== null, 'term 行回滚恢复' );
	assertSame( 1, count( ( new TermMeta() )->row->select( array( 'term_id' => 11 ) ) ), 'termmeta 清理随事务回滚' );
	assertSame( 1, count( ( new TermRelationships() )->select( array( 'term_taxonomy_id' => 101 ) ) ), '文章关联回滚恢复' );
} );

test( 'admin/terms 与 admin/term-form 模块：菜单、鉴权、module_data 与模板接线', static function (): void {
	$fixture = termMgmtFixture();

	assertTrue( in_array( TermsModule::class, DashboardMenu::coreClasses(), true ), 'terms 模块已进入核心菜单清单' );
	assertSame( 'Terms', TermsModule::getMenuConfig()['label'] );
	assertSame( 'admin', TermsModule::getMenuConfig()['role'] );

	$body = termMgmtApi( $fixture, 'GET', '/api/module/admin/terms', array( 'taxonomy' => 'category' ) );
	assertSame( 200, $body['status'] );
	$structure = $body['data']['structure'];
	assertTrue( str_contains( $structure, 'var module_data = ' ) );
	assertTrue( str_contains( $structure, '"taxonomy":"category"' ) );
	assertTrue( str_contains( $structure, '"hierarchical":true' ) );
	assertTrue( str_contains( $structure, "#vue-terms-app" ) );
	assertTrue( str_contains( $structure, "wkr_query('admin/term-options'" ) );
	assertTrue( str_contains( $structure, "wkr_query('admin/terms'" ) );
	assertTrue( str_contains( $structure, 'requestId' ), '列表查询有并发请求防串' );
	assertTrue( str_contains( $structure, "wkr_action('admin/insert-term'" ) );
	assertTrue( str_contains( $structure, "wkr_action('admin/delete-term'" ) );
	assertTrue( str_contains( $structure, "wkr_ajax_modal('admin/term-form'" ) );
	assertTrue( str_contains( $structure, 'wkr_mount_vue' ) );

	$form = termMgmtApi( $fixture, 'GET', '/api/module/admin/term-form', array( 'term_taxonomy_id' => 101 ) );
	assertSame( 200, $form['status'] );
	$formStructure = $form['data']['structure'];
	assertTrue( str_contains( $formStructure, '"parent":10' ) );
	assertTrue( str_contains( $formStructure, '"term_id":11' ) );
	assertTrue( str_contains( $formStructure, '"taxonomy_label":"分类"' ) );
	assertTrue( str_contains( $formStructure, '"editTerm":"编辑分类项"' ) );
	assertTrue( str_contains( $formStructure, 'exclude_tree' ) );
	assertTrue( str_contains( $formStructure, "wkr_action('admin/update-term'" ) );
	assertTrue( str_contains( $formStructure, 'wkr_mount_vue' ) );

	assertSame( 401, termMgmtApi( $fixture, 'GET', '/api/module/admin/terms', array(), null )['status'] );
	assertSame( 403, termMgmtApi( $fixture, 'GET', '/api/module/admin/terms', array(), 7 )['status'] );
	assertSame( 401, termMgmtApi( $fixture, 'GET', '/api/module/admin/term-form', array( 'term_taxonomy_id' => 101 ), null )['status'] );
	assertSame( 403, termMgmtApi( $fixture, 'GET', '/api/module/admin/term-form', array( 'term_taxonomy_id' => 101 ), 7 )['status'] );
	assertSame( 422, termMgmtApi( $fixture, 'GET', '/api/module/admin/term-form', array() )['status'] );
	assertSame( 404, termMgmtApi( $fixture, 'GET', '/api/module/admin/term-form', array( 'term_taxonomy_id' => 999 ) )['status'] );
} );

test( '分类项层级编排与查询层不注册钩子、不直写 SQL', static function (): void {
	$files = array(
		'Service/TermHierarchy.php',
		'Api/Query/Admin/Terms.php',
		'Api/Query/Admin/TermOptions.php',
		'Api/Module/Admin/Terms.php',
		'Api/Module/Admin/TermForm.php',
	);
	foreach ( $files as $rel ) {
		$source = (string) file_get_contents( WKR_ROOT . '/src/' . $rel );
		assertTrue( ! str_contains( $source, 'add_action(' ) && ! str_contains( $source, 'add_filter(' ), $rel . ' 不注册钩子' );
		assertTrue( ! str_contains( $source, '->query(' ), $rel . ' 不裸写 SQL' );
	}

	$hierarchy = new TermHierarchy( array() );
	assertSame( array(), $hierarchy->order(), '空行列表返回空数组' );
} );
