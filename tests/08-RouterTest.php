<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\DB\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Router;
use App\Service\ServiceException;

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

/**
 * 异常流探针：按模式抛出四类异常，验证 Router 的映射边界，不依赖业务表。
 */
class RouterExceptionProbe extends \App\Api\BaseApi {
	public static string $mode = '';

	#[\Override]
	protected function process( Request $request ): mixed {
		switch ( static::$mode ) {
			case 'validation':
				throw HttpException::validationError( array( 'device' => 'Invalid device address' ) );
			case 'service':
				throw new ServiceException( 'registration_closed', 'Registration is closed', 403 );
			case 'argument':
				throw new InvalidArgumentException( 'Bad parameter' );
			default:
				throw new LogicException( 'Unexpected failure' );
		}
	}
}

class_alias( RouterExceptionProbe::class, 'App\\Api\\ExceptionFlow\\Probe' );

function routerExceptionBody( string $mode ): array {
	RouterExceptionProbe::$mode = $mode;
	$_SERVER['REQUEST_URI']    = '/api/exception-flow/probe';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array();
	Auth::clearCurrentUser();

	$response = ( new Router( new Database( cacheFixture() ) ) )->dispatch( Request::fromGlobals() );

	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$raw = (string) ob_get_clean();
	error_reporting( $level );

	$decoded = json_decode( $raw, true );

	return is_array( $decoded ) ? $decoded : array();
}

test( 'Router 映射 HttpException：保留状态码、错误码与字段错误', function (): void {
	$body = routerExceptionBody( 'validation' );
	assertSame( 422, $body['status'] );
	assertSame( 'validation_failed', $body['error']['code'] );
	assertSame( 'Invalid device address', $body['error']['errors']['device'] );
} );

test( 'Router 映射 ServiceException：保留状态码、错误码与字段错误', function (): void {
	$body = routerExceptionBody( 'service' );
	assertSame( 403, $body['status'] );
	assertSame( 'registration_closed', $body['error']['code'] );
} );

test( 'Router 兜底映射 InvalidArgumentException：400 invalid_argument', function (): void {
	$body = routerExceptionBody( 'argument' );
	assertSame( 400, $body['status'] );
	assertSame( 'invalid_argument', $body['error']['code'] );
	assertSame( 'Bad parameter', $body['error']['message'] );
} );

test( 'Router 不吞未预期异常：LogicException 继续冒泡给 Application', function (): void {
	RouterExceptionProbe::$mode = 'unexpected';
	$_SERVER['REQUEST_URI']    = '/api/exception-flow/probe';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array();
	Auth::clearCurrentUser();

	$caught = null;
	try {
		( new Router( new Database( cacheFixture() ) ) )->dispatch( Request::fromGlobals() );
	} catch ( LogicException $e ) {
		$caught = $e;
	}
	assertTrue( $caught instanceof LogicException, '未预期异常应继续冒泡' );
} );
