<?php
declare( strict_types=1 );

use App\DB\RequestRowCache;
use App\Http\Request;
use App\Router;

/**
 * 模块系统：类即接口，Router 按路径直接命中，核心与主题模块按命名空间各读模板。
 */

function moduleDispatch( string $path, bool $loggedIn = true ): string {
	$fixture = permissionFunctionFixture( array( 'author' ) );
	if ( $loggedIn ) {
		resolvePermissionIdentity( $fixture[1] );
	}

	$_SERVER['REQUEST_URI']    = $path;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array();

	$request  = Request::fromGlobals();
	$response = ( new Router( $fixture[1] ) )->dispatch( $request );

	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = (string) ob_get_clean();
	error_reporting( $level );

	return $body;
}

test( '模块类由 Router 按路径命中，返回结构、资源与初始化数据', function (): void {
	$body = moduleDispatch( '/api/module/overview' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '"type":"html"' ) );
	assertTrue( str_contains( $body, '"template":"' ) );
	assertTrue( str_contains( $body, '"theme":"default"' ) );
	assertTrue( str_contains( $body, '/src/Api/Module/Overview/script.js' ) );
	assertTrue( str_contains( $body, '站点' ) );
} );

test( '匿名访问面板模块返回 401', function (): void {
	$body = moduleDispatch( '/api/module/overview', false );

	assertTrue( str_contains( $body, '"status":401' ) );
	assertTrue( str_contains( $body, 'unauthorized' ) );
} );

test( '权限查看模块按路径命中并返回模板与脚本', function (): void {
	$body = moduleDispatch( '/api/module/permissions' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '/src/Api/Module/Permissions/script.js' ) );
	assertTrue( str_contains( $body, '当前用户' ) );
	assertTrue( str_contains( $body, '能力' ) );
} );

test( '文章列表模块按路径命中并声明依赖脚本', function (): void {
	$body = moduleDispatch( '/api/module/posts' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '/src/Api/Module/Posts/script.js' ) );
	assertTrue( str_contains( $body, '/assets/list.js' ) );
	assertTrue( str_contains( $body, '"post_type"' ) === false );

	$structure = json_decode( $body, true );
	assertSame(
		array( 'publish', 'future', 'private', 'pending', 'draft', 'auto-draft', 'trash', 'inherit' ),
		$structure['data']['structure']['data']['statuses']
	);
	assertSame( '已发布', $structure['data']['structure']['data']['status_labels']['publish'] );
	assertSame( '文章', $structure['data']['structure']['data']['type_labels']['post'] );
} );

test( '面板对未知模块不回退到菜单首项，交由接口报错', function (): void {
	$app = (string) file_get_contents( dirname( __DIR__ ) . '/dashboard/app.js' );

	assertTrue( str_contains( $app, 'indexOf( parsed.module ) >= 0' ) === false );
	assertTrue( str_contains( $app, "parsedHash.module === '' ? ( menuModulePaths[ 0 ] || '' ) : parsedHash.module" ) );
} );

test( '列表筛选变化经公共层回写参数，普通页面仍可本地重查', function (): void {
	$listScript = (string) file_get_contents( dirname( __DIR__ ) . '/assets/list.js' );
	$common     = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );
	$shell      = (string) file_get_contents( dirname( __DIR__ ) . '/dashboard/app.js' );

	assertTrue( str_contains( $listScript, 'onParamsChange: {' ) );
	assertTrue( str_contains( $listScript, 'this.onParamsChange( Object.assign( {}, this.filters ) )' ) );
	assertTrue( str_contains( $listScript, 'Number( this.filters.page ) + 1' ) );
	assertTrue( str_contains( $listScript, 'Number( this.filters.page ) || 1' ) );
	assertTrue( str_contains( $common, 'setParamsChangeHandler: setParamsChangeHandler' ) );
	assertTrue( str_contains( $shell, 'setParamsChangeHandler( function ( modulePath, moduleParams )' ) );
} );

test( 'Posts 搜索仅在回车时提交且 URL 参数移除后同步清空', function (): void {
	$root     = dirname( __DIR__ );
	$template = (string) file_get_contents( $root . '/src/Api/Module/Posts/view.php' );
	$script   = (string) file_get_contents( $root . '/src/Api/Module/Posts/script.js' );
	$common   = (string) file_get_contents( $root . '/assets/wkr.js' );

	assertTrue( str_contains( $template, 'v-model="searchDraft"' ) );
	assertTrue( str_contains( $template, '@keydown.enter.prevent="update( { search: searchDraft } )"' ) );
	assertFalse( str_contains( $template, '@keyup=' ) );
	assertTrue( str_contains( $template, 'v-if="filters.search"' ) );
	assertTrue( str_contains( $template, 'class="tag is-info is-light"' ) );
	assertTrue( str_contains( $template, 'aria-label="' ) );
	assertTrue( str_contains( $template, '@click="clearSearch"' ) );
	assertTrue( str_contains( $script, "'filters.search'( value )" ) );
	assertTrue( str_contains( $script, "this.searchDraft = '';" ) );
	assertTrue( str_contains( $script, "this.update( { search: '' } );" ) );
	assertTrue( str_contains( $common, 'moduleState.params = Object.assign( {}, params || {} );' ) );
} );

test( '模块重复注册保留首次实现并告警', function (): void {
	$common = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );

	$guardAt   = strpos( $common, 'Object.prototype.hasOwnProperty.call( components, modulePath )' );
	$warningAt = strpos( $common, "console.warn( 'Module already registered: ' + modulePath );" );
	$assignAt  = strpos( $common, 'components[ modulePath ] = componentOptions;' );

	assertTrue( $guardAt !== false );
	assertTrue( $warningAt !== false );
	assertTrue( $assignAt !== false );
	assertTrue( $guardAt < $warningAt );
	assertTrue( $warningAt < $assignAt );
} );

test( '未定义的模块类返回 404，非法类名返回 404', function (): void {
	$missing = moduleDispatch( '/api/module/missing' );

	assertTrue( str_contains( $missing, '"status":404' ) );
	assertTrue( str_contains( $missing, 'endpoint_not_found' ) );

	$invalid = moduleDispatch( '/api/module/bad.name' );

	assertTrue( str_contains( $invalid, '"status":404' ) );
} );

test( '文章编辑器模块按路径命中，交付模板、脚本与初始参数', function (): void {
	$body = moduleDispatch( '/api/module/post-editor' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '/src/Api/Module/PostEditor/script.js' ) );
	assertTrue( str_contains( $body, '"post_id":0' ) );
	assertTrue( str_contains( $body, '/assets/post-editor.js' ) );

	// 编辑逻辑已收敛到公共构建器，入口脚本只保留类型分发的换挂逻辑。
	$entry  = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/Module/PostEditor/script.js' );
	$shared = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-editor.js' );

	assertTrue( str_contains( $entry, 'modules.postEditorModule(' ) );
	assertTrue( str_contains( $entry, 'form_module' ) );
	assertTrue( str_contains( $shared, 'Number( this.moduleData.post_id ) || 0' ) );
} );

test( '文章编辑器模块：匿名返回 401，非法类型返回 400', function (): void {
	$guest = moduleDispatch( '/api/module/post-editor', false );
	assertTrue( str_contains( $guest, '"status":401' ) );

	$fixture = permissionFunctionFixture( array( 'author' ) );
	resolvePermissionIdentity( $fixture[1] );

	$_SERVER['REQUEST_URI']    = '/api/module/post-editor?post_type=product';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array( 'post_type' => 'product' );

	$request  = Request::fromGlobals();
	$response = ( new Router( $fixture[1] ) )->dispatch( $request );

	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = (string) ob_get_clean();
	error_reporting( $level );

	assertTrue( str_contains( $body, '"status":400' ) );
	assertTrue( str_contains( $body, 'invalid_post_type' ) );
} );

test( '编辑器按类型分发：存在类型专属表单类时返回 form_module', function (): void {
	$fixture = permissionFunctionFixture( array( 'author' ) );
	resolvePermissionIdentity( $fixture[1] );

	// page 类型已按约定落了专属表单类，返回其模块路径。
	$_SERVER['REQUEST_URI']    = '/api/module/post-editor?post_type=page';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array( 'post_type' => 'page' );

	$request  = Request::fromGlobals();
	$response = ( new Router( $fixture[1] ) )->dispatch( $request );

	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = (string) ob_get_clean();
	error_reporting( $level );

	assertTrue( str_contains( $body, '"status":200' ) );
	$jsonBody = str_replace( '\/', '/', $body );
	assertTrue( str_contains( $jsonBody, 'post-editor/page' ) );

	// post 类型有专属表单类。
	$_SERVER['REQUEST_URI'] = '/api/module/post-editor';
	$_GET                   = array();

	$response = ( new Router( $fixture[1] ) )->dispatch( Request::fromGlobals() );

	ob_start();
	$response->send();
	$body = (string) ob_get_clean();

	assertTrue( str_contains( str_replace( '\/', '/', $body ), '"form_module":"post-editor/post"' ) );

	// 已声明但无表单实现的类型（主题声明的 radio）显式 404，不静默回落。
	$_SERVER['REQUEST_URI'] = '/api/module/post-editor?post_type=radio';
	$_GET                   = array( 'post_type' => 'radio' );

	$response = ( new Router( $fixture[1] ) )->dispatch( Request::fromGlobals() );

	ob_start();
	$response->send();
	$body = (string) ob_get_clean();

	assertTrue( str_contains( $body, '"status":404' ) );
	assertTrue( str_contains( $body, 'form_not_found' ) );
} );

test( 'page 类型表单模块按自身路径命中', function (): void {
	$body = moduleDispatch( '/api/module/post-editor/page' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '"post_type":"page"' ) );
	assertTrue( str_contains( $body, '/src/Api/Module/PostEditor/Page/script.js' ) );
	assertTrue( str_contains( $body, '/assets/post-editor.js' ) );
} );

test( '编辑器编辑 revision 时按原文类型分发表单', function (): void {
	RequestRowCache::reset();
	$fixture  = permissionFunctionFixture( array( 'author' ) );
	$database = $fixture[1];
	$database->connection()->exec( 'CREATE TABLE wp_posts (
		ID INTEGER PRIMARY KEY,
		post_author INTEGER DEFAULT 0,
		post_date TEXT DEFAULT "",
		post_title TEXT DEFAULT "",
		post_status TEXT DEFAULT "publish",
		post_parent INTEGER DEFAULT 0,
		post_type TEXT DEFAULT "post"
	)' );
	$database->connection()->insert( 'posts', array( 'ID' => 201, 'post_title' => 'A Page', 'post_author' => 7, 'post_type' => 'page' ) );
	$database->connection()->insert( 'posts', array( 'ID' => 202, 'post_title' => 'A Page Draft', 'post_author' => 7, 'post_parent' => 201, 'post_type' => 'revision' ) );
	$GLOBALS['wpdb'] = $database->wpdb();
	resolvePermissionIdentity( $database );

	$_SERVER['REQUEST_URI']    = '/api/module/post-editor?post_id=202';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array( 'post_id' => '202' );

	$request  = Request::fromGlobals();
	$response = ( new Router( $database ) )->dispatch( $request );

	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = (string) ob_get_clean();
	error_reporting( $level );

	assertTrue( str_contains( $body, '"status":200' ) );
	$jsonBody = str_replace( '\/', '/', $body );
	assertTrue( str_contains( $jsonBody, '"form_module":"post-editor/page"' ) );
	assertTrue( str_contains( $jsonBody, '"post_type":"page"' ) );
} );

test( '文章编辑器模块：编辑他人文章返回 403', function (): void {
	$fixture  = permissionFunctionFixture( array( 'author' ) );
	$database = $fixture[1];
	$database->connection()->exec( 'CREATE TABLE wp_posts (
		ID INTEGER PRIMARY KEY,
		post_author INTEGER DEFAULT 0,
		post_date TEXT DEFAULT "",
		post_title TEXT DEFAULT "",
		post_status TEXT DEFAULT "publish",
		post_type TEXT DEFAULT "post"
	)' );
	$database->connection()->insert( 'posts', array( 'ID' => 102, 'post_title' => 'Theirs', 'post_author' => 8 ) );
	$GLOBALS['wpdb'] = $database->wpdb();
	resolvePermissionIdentity( $database );

	$_SERVER['REQUEST_URI']    = '/api/module/post-editor?post_id=102';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array( 'post_id' => '102' );

	$request  = Request::fromGlobals();
	$response = ( new Router( $database ) )->dispatch( $request );

	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = (string) ob_get_clean();
	error_reporting( $level );

	assertTrue( str_contains( $body, '"status":403' ) );
	assertTrue( str_contains( $body, 'forbidden' ) );
} );
