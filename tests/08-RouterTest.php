<?php
declare( strict_types=1 );

use App\DB\Database;
use App\Http\Request;
use App\Router;

/**
 * 路由只分发到不需要查库的 endpoint/text，测试不依赖数据库与 Redis。
 */
function routerResponseBody( string $uri, bool $apiOnly ): string {
	$_SERVER['REQUEST_URI']    = $uri;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array();

	$request  = Request::fromGlobals();
	$response = ( new Router( new Database( cacheFixture() ), $apiOnly ) )->dispatch( $request );

	// 测试运行器已输出文本，send() 里的 header 调用会告警；仅在此屏蔽。
	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = ob_get_clean();
	error_reporting( $level );

	return (string) $body;
}

test( '普通模式要求 /api 前缀', function (): void {
	assertSame( 'Hello, worker!' . PHP_EOL, routerResponseBody( '/api/endpoint/text', false ) );
	assertTrue( str_contains( routerResponseBody( '/endpoint/text', false ), '"code":"not_found"' ) );
} );

test( '纯 API 站点使用不带前缀的路径', function (): void {
	assertSame( 'Hello, worker!' . PHP_EOL, routerResponseBody( '/endpoint/text', true ) );
	assertTrue( str_contains( routerResponseBody( '/api/endpoint/text', true ), '"code":"endpoint_not_found"' ) );
	assertTrue( str_contains( routerResponseBody( '/', true ), '"code":"not_found"' ) );
} );
