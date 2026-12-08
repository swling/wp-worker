<?php
declare( strict_types=1 );

use App\DB\Database;
use App\Http\Request;
use App\Router;

/**
 * 模块系统：类即接口，Router 按路径直接命中，核心与主题模块按命名空间各读模板。
 */

function moduleDispatch( string $path ): string {
	$_SERVER['REQUEST_URI']    = $path;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array();

	$request  = Request::fromGlobals();
	$response = ( new Router( new Database( cacheFixture() ) ) )->dispatch( $request );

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
	assertTrue( str_contains( $app, "parsed.module === '' ? ( menuModulePaths[ 0 ] || '' ) : parsed.module" ) );
} );

test( '未定义的模块类返回 404，非法类名返回 404', function (): void {
	$missing = moduleDispatch( '/api/module/missing' );

	assertTrue( str_contains( $missing, '"status":404' ) );
	assertTrue( str_contains( $missing, 'endpoint_not_found' ) );

	$invalid = moduleDispatch( '/api/module/bad.name' );

	assertTrue( str_contains( $invalid, '"status":404' ) );
} );
