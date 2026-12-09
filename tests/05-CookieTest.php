<?php
declare( strict_types=1 );

use App\Api\Action\Auth\Logout;
use App\Api\ActionApi;
use App\Auth\Token;
use App\DB\Database;
use App\Http\Cookie;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;

final class CookieTestActionApi extends ActionApi {
	/** @var array<int, string> */
	#[\Override]
	protected array $methods = array( 'GET', 'POST' );

	/** @return array<string, mixed> */
	#[\Override]
	protected function validate( Request $request ): array {
		return array();
	}

	/** @return array<string, mixed> */
	#[\Override]
	protected function execute( array $input ): mixed {
		return array( 'ok' => true );
	}
}

function withCookie( ?string $token, Closure $callback ): mixed {
	$backup = $_COOKIE;

	if ( $token === null ) {
		unset( $_COOKIE[ Cookie::TOKEN_NAME ] );
	} else {
		$_COOKIE[ Cookie::TOKEN_NAME ] = $token;
	}

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = '/';

	try {
		return $callback( Request::fromGlobals() );
	} finally {
		$_COOKIE = $backup;
	}
}

function cookieClaims( ?string $token ): ?array {
	return withCookie(
		$token,
		static fn ( Request $request ): ?array => Token::claimsFromRequest( $request )
	);
}

/** @return array<string, string> */
function responseHeaders( Response $response ): array {
	$property = new ReflectionProperty( Response::class, 'headers' );

	return $property->getValue( $response );
}

function handleTestApi( string $class, ?string $token, string $method = 'GET', array $server = array() ): Response {
	$backupServer = $_SERVER;
	$backupCookie = $_COOKIE;
	$config       = tokenConfig( 120, 60 );

	$_SERVER['REQUEST_METHOD'] = $method;
	$_SERVER['REQUEST_URI']    = '/api/action/auth/logout';
	$_SERVER['HTTP_HOST']      = 'worker.test';
	unset( $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_AUTHORIZATION'] );
	unset( $_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'] );

	foreach ( $server as $key => $value ) {
		$_SERVER[ $key ] = $value;
	}

	if ( $token === null ) {
		unset( $_COOKIE[ Cookie::TOKEN_NAME ] );
	} else {
		$_COOKIE[ Cookie::TOKEN_NAME ] = $token;
	}

	Token::configure( $config );

	try {
		$api = new $class( new Database( $config ) );

		return $api->handle( Request::fromGlobals() );
	} finally {
		$_SERVER = $backupServer;
		$_COOKIE = $backupCookie;
	}
}

test( 'Set-Cookie 带 HttpOnly、SameSite 与有效期，https 时加 Secure', function (): void {
	$request  = withCookie( null, static fn ( Request $r ): Request => $r );
	$response = Cookie::attach( Response::json( array() ), $request, 'abc', 120 );

	$property = new ReflectionProperty( Response::class, 'headers' );
	$headers  = $property->getValue( $response );
	$setCookie = $headers['Set-Cookie'];

	assertTrue( str_contains( $setCookie, Cookie::TOKEN_NAME . '=abc' ) );
	assertTrue( str_contains( $setCookie, 'Path=/' ) );
	assertTrue( str_contains( $setCookie, 'HttpOnly' ) );
	assertTrue( str_contains( $setCookie, 'SameSite=Strict' ) );
	assertTrue( str_contains( $setCookie, 'Max-Age=120' ) );
	assertFalse( str_contains( $setCookie, 'Secure' ) );

	$_SERVER['HTTPS'] = 'on';

	try {
		$secureRequest = Request::fromGlobals();
		$secure        = Cookie::attach( Response::json( array() ), $secureRequest, 'abc', 120 );
		$secureHeaders = $property->getValue( $secure );

		assertTrue( str_contains( $secureHeaders['Set-Cookie'], 'Secure' ) );
	} finally {
		unset( $_SERVER['HTTPS'] );
	}
} );

test( 'cookie 中的令牌可解析，Bearer 仍兼容', function (): void {
	$config = tokenConfig();
	Token::configure( $config );
	$token = Token::signToken( 42 );

	$claims = cookieClaims( $token );
	assertSame( 42, $claims['id'] ?? null );

	// 无 cookie 时仍从 Authorization 读取，兼容非浏览器客户端。
	$bearer = withCookie(
		null,
		static function ( Request $request ) use ( $token ): ?array {
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;

			try {
				return Token::claimsFromRequest( $request );
			} finally {
				unset( $_SERVER['HTTP_AUTHORIZATION'] );
			}
		}
	);
	assertSame( 42, $bearer['id'] ?? null );
} );

test( 'cookie 优先于 Bearer，登录签发与续签登记到同一待写槽位', function (): void {
	$config = tokenConfig();
	Token::configure( $config );

	$cookieToken = Token::signToken( 1 );
	$bearerToken = Token::signToken( 2 );

	$claims = withCookie(
		$cookieToken,
		static function ( Request $request ) use ( $bearerToken ): ?array {
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearerToken;

			try {
				return Token::claimsFromRequest( $request );
			} finally {
				unset( $_SERVER['HTTP_AUTHORIZATION'] );
			}
		}
	);
	assertSame( 1, $claims['id'] ?? null );

	Token::configure( $config );
	assertSame( null, Token::getCookieToken() );
	assertFalse( Token::shouldClearCookie() );

	Token::setCookieToken( $cookieToken );
	assertSame( $cookieToken, Token::getCookieToken() );

	Token::configure( $config );
	Token::clearCookie();
	assertTrue( Token::shouldClearCookie() );
	assertSame( null, Token::getCookieToken() );
} );

test( '登出清 cookie 的属性包含过期与 Max-Age=0', function (): void {
	$request = withCookie( null, static fn ( Request $r ): Request => $r );
	$clear   = Cookie::forget( Response::json( array() ), $request );

	assertSame( 200, $clear->status() );

	$reflection = new ReflectionProperty( Response::class, 'headers' );
	$headers    = $reflection->getValue( $clear );
	$setCookie  = $headers['Set-Cookie'];

	assertTrue( str_contains( $setCookie, Cookie::TOKEN_NAME . '=' ) );
	assertTrue( str_contains( $setCookie, 'HttpOnly' ) );
	assertTrue( str_contains( $setCookie, 'SameSite=Strict' ) );
	assertTrue( str_contains( $setCookie, 'Max-Age=0' ) );
	assertTrue( str_contains( $setCookie, 'Expires=' ) );
} );

test( '续签头只给 Bearer，cookie 路径只写 no-store cookie', function (): void {
	$config = tokenConfig( 120, 60 );
	Token::configure( $config );
	$nearExpiry = tokenFor( $config, 42, time() + 30 );

	$cookieResponse = handleTestApi( CookieTestActionApi::class, $nearExpiry );
	$cookieHeaders  = responseHeaders( $cookieResponse );
	assertFalse( isset( $cookieHeaders['X-Renewed-Token'] ) );
	assertTrue( str_contains( $cookieHeaders['Set-Cookie'] ?? '', Cookie::TOKEN_NAME . '=' ) );
	assertSame( 'no-store', $cookieHeaders['Cache-Control'] ?? null );

	$bearerResponse = handleTestApi(
		CookieTestActionApi::class,
		null,
		'GET',
		array( 'HTTP_AUTHORIZATION' => 'Bearer ' . $nearExpiry )
	);
	$bearerHeaders = responseHeaders( $bearerResponse );
	assertTrue( isset( $bearerHeaders['X-Renewed-Token'] ) );
	assertFalse( isset( $bearerHeaders['Set-Cookie'] ) );
} );

test( 'POST 拦截跨站来源，同源与服务器客户端放行', function (): void {
	try {
		handleTestApi( CookieTestActionApi::class, null, 'POST', array( 'HTTP_ORIGIN' => 'https://evil.test' ) );
		fail( '跨站 POST 应被拒绝' );
	} catch ( HttpException $e ) {
		assertSame( 403, $e->status );
		assertSame( 'invalid_origin', $e->errorCode );
	}

	assertSame(
		200,
		handleTestApi(
			CookieTestActionApi::class,
			null,
			'POST',
			array( 'HTTP_ORIGIN' => 'https://worker.test', 'HTTPS' => 'on' )
		)->status()
	);
	assertSame( 200, handleTestApi( CookieTestActionApi::class, null, 'POST' )->status() );
} );

test( '登出必须携带有效令牌，未登录不发清 cookie 头', function (): void {
	try {
		handleTestApi( Logout::class, null, 'POST' );
		fail( '无令牌登出应被拒绝' );
	} catch ( HttpException $e ) {
		assertSame( 401, $e->status );
	}

	$config = tokenConfig( 120, 60 );
	Token::configure( $config );
	$response = handleTestApi( Logout::class, Token::signToken( 9 ), 'POST' );

	assertSame( 200, $response->status() );
	assertTrue( str_contains( responseHeaders( $response )['Set-Cookie'] ?? '', 'Max-Age=0' ) );
} );

test( 'X-Forwarded-Proto 以最右侧值为准，忽略客户端伪造的首段', function (): void {
	$secure = withCookie(
		null,
		static function ( Request $request ): bool {
			$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http, https';

			try {
				return Request::fromGlobals()->isSecure();
			} finally {
				unset( $_SERVER['HTTP_X_FORWARDED_PROTO'] );
			}
		}
	);

	assertTrue( $secure );
} );
