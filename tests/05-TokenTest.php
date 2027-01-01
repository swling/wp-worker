<?php
declare( strict_types=1 );

use App\Auth\Token;
use App\Auth\TokenClaims;
use App\Config;
use App\Http\Request;

function tokenConfig( int $ttl = 120, int $renewBefore = 60, string $database = 'db_a' ): Config {
	$values = fixtureConfig( $database );
	$values['app']['token_ttl']          = $ttl;
	$values['app']['token_renew_before'] = $renewBefore;

	return Config::fromArray( $values );
}

function tokenSecretConfig( string $secret, string $database = 'db_a' ): Config {
	$values                        = fixtureConfig( $database );
	$values['app']['token_secret'] = $secret;

	return Config::fromArray( $values );
}

function tokenFor( Config $config, int $userId, int $expiry, string $version = '0' ): string {
	$payload = $userId . '|' . $expiry . '|' . $version;
	$secret  = hash_hmac( 'sha256', $config->dbIdentity(), $config->dbPassword );

	return $payload . '|' . hash_hmac( 'sha256', $payload, $secret );
}

function withBearer( ?string $token, Closure $callback ): mixed {
	$backup = $_SERVER;

	if ( $token === null ) {
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
	} else {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
	}

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = '/';

	try {
		return $callback( Request::fromGlobals() );
	} finally {
		$_SERVER = $backup;
	}
}

function bearerClaims( ?string $token ): ?TokenClaims {
	return withBearer(
		$token,
		static fn ( Request $request ): ?TokenClaims => Token::getRequestClaims( $request )
	);
}

test( '令牌由用户 ID、过期时间、会话代际和签名四段组成', function (): void {
	$config = tokenConfig();
	Token::configure( $config );

	$token = Token::signToken( 42, 'abc123' );
	$parts = explode( '|', $token );

	assertSame( 4, count( $parts ) );
	assertTrue( ctype_digit( $parts[0] ) );
	assertTrue( ctype_digit( $parts[1] ) );
	assertSame( 'abc123', $parts[2] );
	assertSame( tokenFor( $config, 42, (int) $parts[1], 'abc123' ), $token );
} );

test( 'Bearer 令牌可解析出用户 ID 与过期时间', function (): void {
	$config = tokenConfig();
	Token::configure( $config );

	$claims = bearerClaims( Token::signToken( 42 ) );

	assertSame( 42, $claims?->userId );
	assertTrue( $claims !== null && $claims->expiry > time() );
} );

test( '缺失、格式错误、篡改与过期令牌一律拒绝', function (): void {
	$config = tokenConfig();
	Token::configure( $config );

	$token    = Token::signToken( 42 );
	$parts    = explode( '|', $token );
	$parts[3] = strrev( $parts[3] );

	assertSame( null, bearerClaims( null ) );
	assertSame( null, bearerClaims( 'not-a-token' ) );
	assertSame( null, bearerClaims( implode( '|', $parts ) ) );
	assertSame( null, bearerClaims( tokenFor( $config, 42, time() - 10 ) ) );
} );

test( '不同域名的令牌不能互相通过校验', function (): void {
	Token::configure( tokenConfig( 120, 60, 'db_a' ) );
	$token = Token::signToken( 7 );

	Token::configure( tokenConfig( 120, 60, 'db_b' ) );

	assertSame( null, bearerClaims( $token ), '密钥由数据库配置派生，换库后旧令牌应失效' );
} );

test( '临近过期时续签，配置重置会清空本请求续签令牌', function (): void {
	$config = tokenConfig( 60, 60 );
	Token::configure( $config );
	$token = Token::signToken( 9 );

	assertSame( null, Token::getRenewedToken() );

	withBearer(
		$token,
		static function ( Request $request ): void {
			Token::refreshFromRequest( $request );
		}
	);

	$renewed = Token::getRenewedToken();
	assertTrue( is_string( $renewed ) );

	$claims = bearerClaims( $renewed );
	assertSame( 9, $claims?->userId );

	Token::configure( $config );
	assertSame( null, Token::getRenewedToken(), 'configure() 每请求重置续签状态' );
} );

test( '剩余有效期充足时不续签', function (): void {
	Token::configure( tokenConfig( 120, 60 ) );
	$token = Token::signToken( 9 );

	withBearer(
		$token,
		static function ( Request $request ): void {
			Token::refreshFromRequest( $request );
		}
	);

	assertSame( null, Token::getRenewedToken() );
} );

test( '到期秒不再有效，cookie 与 Bearer 来源可区分', function (): void {
	$config = tokenConfig( 120, 60 );
	Token::configure( $config );
	assertSame( null, bearerClaims( tokenFor( $config, 9, time() ) ) );

	Token::configure( $config );
	withBearer(
		Token::signToken( 9 ),
		static fn ( Request $request ): ?TokenClaims => Token::getRequestClaims( $request )
	);
	assertTrue( Token::requestUsesBearer() );

	Token::configure( $config );
	withCookie(
		Token::signToken( 9 ),
		static fn ( Request $request ): ?TokenClaims => Token::getRequestClaims( $request )
	);
	assertFalse( Token::requestUsesBearer() );
} );

test( '独立签名密钥与数据库密码派生互不通用，切换时按配置缓存重算', function (): void {
	$secretA = tokenSecretConfig( 'independent-secret-a' );
	$secretB = tokenSecretConfig( 'independent-secret-b' );

	Token::configure( $secretA );
	$tokenA = Token::signToken( 11 );

	Token::configure( $secretB );
	assertSame( null, bearerClaims( $tokenA ), '不同签名密钥的令牌不能互相通过' );

	Token::configure( tokenConfig() );
	assertSame( null, bearerClaims( $tokenA ), '独立密钥签发的令牌不能被回退公式验过' );

	$legacyClaims = bearerClaims( tokenFor( tokenConfig(), 11, time() + 100 ) );
	assertSame( 11, $legacyClaims?->userId, '未配置独立密钥时仍按数据库密码派生验签' );

	Token::configure( $secretA );
	$claims = bearerClaims( $tokenA );
	assertSame( 11, $claims?->userId, '切回原密钥应命中缓存并验过' );
} );

test( '会话代际纳入签名与解析，续签保留原代际', function (): void {
	$config = tokenConfig( 60, 60 );
	Token::configure( $config );

	$old = Token::signToken( 9, 'aaaa' );
	$new = Token::signToken( 9, 'bbbb' );
	assertTrue( $old !== $new );

	$newClaims = bearerClaims( $new );
	assertSame( 'aaaa', bearerClaims( $old )?->version );
	assertSame( 'bbbb', $newClaims?->version );
	assertTrue( $newClaims !== null && $newClaims->matchesVersion( 'bbbb' ) );
	assertFalse( $newClaims !== null && $newClaims->matchesVersion( 'aaaa' ) );

	withBearer(
		$new,
		static function ( Request $request ): void {
			Token::refreshFromRequest( $request );
		}
	);
	$renewed = Token::getRenewedToken();
	assertTrue( is_string( $renewed ) );
	assertSame( 'bbbb', bearerClaims( $renewed )?->version );
} );
