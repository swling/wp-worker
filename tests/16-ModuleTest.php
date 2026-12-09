<?php
declare( strict_types=1 );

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
