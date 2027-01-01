<?php
declare( strict_types=1 );

use App\Application;
use App\Auth\Auth;
use App\Config;
use App\DB\Database;
use App\Http\Request;
use App\Http\Response;

/**
 * 前端与 API 的错误响应格式分离：前端输出 HTML 错误页，API 维持 JSON 错误信封。
 * 反射调用 Application::dispatch()，避开 handle() 对真实 config.php 与全局输出缓冲的依赖。
 */

function errorFormatConfig( bool $debug = false ): Config {
	$values                   = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';
	$values['app']['debug']   = $debug;

	return Config::fromArray( $values );
}

/**
 * @param array<string, mixed> $query
 */
function errorFormatDispatch( string $uri, Config $config, array $query = array() ): Response {
	$_SERVER['REQUEST_URI']    = $uri;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = $query;

	$database = new Database( $config );
	$GLOBALS['wpdb'] = $database->wpdb();

	$reflection = new ReflectionClass( Application::class );
	$app        = $reflection->newInstanceWithoutConstructor();
	$reflection->getProperty( 'config' )->setValue( $app, $config );

	return $reflection->getMethod( 'dispatch' )->invoke(
		$app,
		Request::fromGlobals(),
		$database
	);
}

/**
 * @return array{status: int, body: string, payload: array<string, mixed>, header: string}
 */
function errorFormatInspect( Response $response ): array {
	$reflection = new ReflectionClass( Response::class );
	$body       = $reflection->getProperty( 'body' )->getValue( $response );
	$payload    = $reflection->getProperty( 'payload' )->getValue( $response );
	$headers    = $reflection->getProperty( 'headers' )->getValue( $response );

	return array(
		'status'  => $response->getStatus(),
		'body'    => (string) $body,
		'payload' => is_array( $payload ) ? $payload : array(),
		'header'  => $headers['Content-Type'] ?? '',
	);
}

test( '前端预期错误返回 HTML 错误页，不套 API 的 JSON 信封', function (): void {
	$previous             = $_SERVER['WKR_THEME'] ?? null;
	$_SERVER['WKR_THEME'] = 'default';

	try {
		$result = errorFormatInspect( errorFormatDispatch( '/', errorFormatConfig(), array( 'paged' => '1001' ) ) );

		assertSame( 400, $result['status'] );
		assertSame( 'text/html; charset=utf-8', $result['header'] );
		assertSame( '<h1>400</h1><p>paged 必须是 1 到 1000 之间的整数</p>', $result['body'] );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( '前端未预期异常返回 HTML 500 错误页', function (): void {
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		$theme = wkrTestThemeName( 'error_format_test' );
		tempTheme(
			$theme,
			"<?php\nreturn array();\n",
			array( 'index.php' => "<?php throw new LogicException( 'Theme failure' );" )
		);
		$_SERVER['WKR_THEME'] = $theme;

		$result = errorFormatInspect( errorFormatDispatch( '/', errorFormatConfig() ) );

		assertSame( 500, $result['status'] );
		assertSame( 'text/html; charset=utf-8', $result['header'] );
		assertSame( '<h1>500</h1><p>Internal Server Error</p>', $result['body'] );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( '前端 debug 错误页仅显示转义后的简短消息', function (): void {
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		$theme = wkrTestThemeName( 'error_format_debug' );
		tempTheme(
			$theme,
			"<?php\nreturn array();\n",
			array( 'index.php' => "<?php throw new LogicException( '<script>x</script>' );" )
		);
		$_SERVER['WKR_THEME'] = $theme;

		$result = errorFormatInspect( errorFormatDispatch( '/', errorFormatConfig( true ) ) );

		assertSame( 500, $result['status'] );
		assertSame( '<h1>500</h1><p>&lt;script&gt;x&lt;/script&gt;</p>', $result['body'] );
		assertFalse( str_contains( $result['body'], '<script>' ) );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( 'API 未预期异常仍返回 JSON 500 错误信封', function (): void {
	RouterExceptionProbe::$mode = 'unexpected';
	Auth::clearCurrentUser();

	$result = errorFormatInspect( errorFormatDispatch( '/api/exception-flow/probe', errorFormatConfig() ) );
	$error  = $result['payload']['error'] ?? array();

	assertSame( 500, $result['status'] );
	assertSame( 'application/json; charset=utf-8', $result['header'] );
	assertSame( 'internal_error', is_array( $error ) ? ( $error['code'] ?? '' ) : '' );
} );
