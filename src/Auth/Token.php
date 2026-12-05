<?php
declare( strict_types=1 );

namespace App\Auth;

use App\Config;
use App\Http\Request;

/**
 * 无状态签名令牌（id|exp|hmac）。
 *
 * 签名密钥从数据库配置派生（dbIdentity 用 dbPassword 做 HMAC），多域名各自
 * 隔离，无需 WP cookie 盐。令牌校验只读字符串，不查库、不读 WP 用户表；
 * 临近过期时签发新令牌，经 X-Renewed-Token 响应头交给前端替换。
 */
final class Token {
	private static string $secret           = '';
	private static int    $tokenTtl         = 3600 * 24 * 30;
	private static int    $tokenRenewBefore = 3600 * 24 * 7;

	// 请求级状态：configure() 每请求重置，不跨请求残留。
	private static ?string $renewedToken = null;

	/**
	 * 每请求注入配置：签名密钥与令牌有效期；重置请求级续签状态。
	 * @param Config $config 应用配置
	 * @return void 无返回值，同时重置本请求的续签状态
	 */
	public static function configure( Config $config ): void {
		static::$secret           = hash_hmac( 'sha256', $config->dbIdentity(), $config->dbPassword );
		static::$tokenTtl         = $config->tokenTtl;
		static::$tokenRenewBefore = $config->tokenRenewBefore;

		static::$renewedToken = null;
	}

	/**
	 * @return ?string 本次请求续签出的新令牌，未续签返回 null
	 */
	public static function renewedToken(): ?string {
		return static::$renewedToken;
	}

	/**
	 * 签发令牌：用户 ID + 过期时间戳 + HMAC 签名。
	 * @param int $userId 用户 ID
	 * @return string 签发的令牌字符串
	 */
	public static function sign( int $userId ): string {
		$payload = $userId . '|' . ( time() + static::$tokenTtl );

		return $payload . '|' . hash_hmac( 'sha256', $payload, static::$secret );
	}

	/**
	 * 每请求轻量校验令牌：有效且临近过期时签发新令牌，不读库、不要求登录。
	 * @param Request $request 当前请求
	 * @return void 无返回值，临近过期时生成续签令牌
	 */
	public static function refreshFromRequest( Request $request ): void {
		$claims = static::claimsFromRequest( $request );
		if ( $claims === null ) {
			return;
		}

		if ( $claims['expiry'] - time() <= static::$tokenRenewBefore ) {
			static::$renewedToken = static::sign( $claims['id'] );
		}
	}

	/**
	 * 取请求令牌并校验，返回用户 ID 与过期时间；缺失或无效返回 null。
	 *
	 * @param Request $request 当前请求
	 * @return array{id: int, expiry: int}|null
	 */
	public static function claimsFromRequest( Request $request ): ?array {
		$token = static::tokenFromRequest( $request );
		if ( $token === null ) {
			return null;
		}

		return static::validatedToken( $token );
	}

	/**
	 * 从 Authorization: Bearer <token> 取出令牌。
	 * @param Request $request 当前请求
	 * @return ?string 请求携带的令牌字符串，缺失返回 null
	 */
	private static function tokenFromRequest( Request $request ): ?string {
		$header = $request->header( 'Authorization' );
		if ( $header === null ) {
			return null;
		}
		if ( ! str_starts_with( $header, 'Bearer ' ) ) {
			return null;
		}

		$token = substr( $header, 7 );

		return $token === '' ? null : $token;
	}

	/**
	 * 校验令牌格式、过期时间与签名，返回用户 ID 与过期时间。
	 *
	 * @param string $token 待校验令牌
	 * @return array{id: int, expiry: int}|null
	 */
	private static function validatedToken( string $token ): ?array {
		$parts = explode( '|', $token );
		if ( count( $parts ) !== 3 ) {
			return null;
		}
		if ( ! ctype_digit( $parts[0] ) ) {
			return null;
		}
		if ( ! ctype_digit( $parts[1] ) ) {
			return null;
		}

		$expiry = (int) $parts[1];
		if ( $expiry < time() ) {
			return null;
		}

		$payload = $parts[0] . '|' . $parts[1];
		if ( ! hash_equals( hash_hmac( 'sha256', $payload, static::$secret ), $parts[2] ) ) {
			return null;
		}

		return array( 'id' => (int) $parts[0], 'expiry' => $expiry );
	}
}
