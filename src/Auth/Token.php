<?php
declare( strict_types=1 );

namespace App\Auth;

use App\Auth\TokenClaims;
use App\Config;
use App\Http\Cookie;
use App\Http\Request;

/**
 * 无状态签名令牌（id|exp|version|hmac）。
 *
 * version 是用户会话代际，由调用方按用户当前代际传入，载荷解析只在本类与
 * TokenClaims 内；改密轮换代际即让此前签发的所有令牌失效。签名密钥由 dbIdentity 与独立密钥
 * token_secret 做 HMAC 派生；未配置 token_secret 时回退用数据库密码派生，
 * 多域名各自隔离，无需 WP cookie 盐。令牌校验只读字符串，不查库、不读 WP 用户表。
 * 浏览器令牌走 httpOnly cookie，服务端签发与续签时写出 cookie；同时保留
 * Authorization: Bearer 读取，供非浏览器客户端与既有调用方使用。
 */
final class Token {
	/** @var string 未轮换代际时的默认令牌代际 */
	public const DEFAULT_VERSION = '0';

	/** @var string 代际格式，签发与 meta 读取共用同一口径 */
	public const VERSION_PATTERN = '/\A[0-9a-f]{1,32}\z/';

	private static string $secret           = '';
	private static int    $tokenTtl         = 3600 * 24 * 30;
	private static int    $tokenRenewBefore = 3600 * 24 * 7;

	// 签名密钥的派生来源：同一配置只算一次 hash_hmac，换库或换密钥材料时重算。
	private static string $secretIdentity = '';
	private static string $secretMaterial = '';

	// 请求级状态：configure() 每请求重置，不跨请求残留。
	private static ?string $renewedToken  = null;
	private static ?string $issuedToken   = null;
	private static bool    $clearCookie   = false;
	private static bool    $bearerUsed    = false;

	/**
	 * 每请求注入配置：签名密钥与令牌有效期；重置请求级续签状态。
	 * @param Config $config 应用配置
	 * @return void 无返回值，同时重置本请求的续签状态
	 */
	public static function configure( Config $config ): void {
		$material = $config->dbPassword;
		if ( $config->tokenSecret !== '' ) {
			$material = $config->tokenSecret;
		}

		if ( static::$secretIdentity !== $config->dbIdentity || static::$secretMaterial !== $material ) {
			static::$secret           = hash_hmac( 'sha256', $config->dbIdentity, $material );
			static::$secretIdentity   = $config->dbIdentity;
			static::$secretMaterial   = $material;
		}

		static::$tokenTtl         = $config->tokenTtl;
		static::$tokenRenewBefore = $config->tokenRenewBefore;

		static::$renewedToken = null;
		static::$issuedToken  = null;
		static::$clearCookie  = false;
		static::$bearerUsed   = false;
	}

	/**
	 * @return ?string 本次请求续签出的新令牌，未续签返回 null
	 */
	public static function getRenewedToken(): ?string {
		return static::$renewedToken;
	}

	/**
	 * 登录成功后登记待写入 cookie 的令牌。
	 * @param string $token 新签发的令牌
	 * @return void 无返回值
	 */
	public static function setCookieToken( string $token ): void {
		static::$issuedToken = $token;
	}

	/**
	 * 登记本次请求需要清除 cookie。
	 * @return void 无返回值
	 */
	public static function clearCookie(): void {
		static::$clearCookie = true;
	}

	/**
	 * @return bool 本次请求是否需要清除 cookie
	 */
	public static function shouldClearCookie(): bool {
		return static::$clearCookie;
	}

	/**
	 * @return bool 本次请求是否用 Authorization: Bearer 提供令牌
	 */
	public static function requestUsesBearer(): bool {
		return static::$bearerUsed;
	}

	/**
	 * 汇总本次请求要写入 cookie 的令牌：登录签发优先，其次续签；两者皆无返回 null。
	 * @return ?string 待写入 cookie 的令牌，无需写入返回 null
	 */
	public static function getCookieToken(): ?string {
		return static::$issuedToken ?? static::$renewedToken;
	}

	/**
	 * @return int 令牌有效期秒数，供 cookie 的 Max-Age 使用
	 */
	public static function getTtl(): int {
		return static::$tokenTtl;
	}

	/**
	 * 签发令牌：用户 ID + 过期时间戳 + 会话代际 + HMAC 签名。
	 * @param int    $userId  用户 ID
	 * @param string $version 会话代际，由调用方按用户当前代际传入
	 * @return string 签发的令牌字符串
	 */
	public static function signToken( int $userId, string $version = self::DEFAULT_VERSION ): string {
		$payload = $userId . '|' . ( time() + static::$tokenTtl ) . '|' . $version;

		return $payload . '|' . hash_hmac( 'sha256', $payload, static::$secret );
	}

	/**
	 * 每请求轻量校验令牌：有效且临近过期时签发新令牌，不读库、不要求登录。
	 * @param Request $request 当前请求
	 * @return void 无返回值，临近过期时生成续签令牌
	 */
	public static function refreshFromRequest( Request $request ): void {
		$claims = static::getRequestClaims( $request );
		if ( $claims === null ) {
			return;
		}

		if ( $claims->expiry - time() <= static::$tokenRenewBefore ) {
			static::$renewedToken = static::signToken( $claims->userId, $claims->version );
		}
	}

	/**
	 * 取请求令牌并校验，返回已解析的令牌声明；缺失或无效返回 null。
	 *
	 * @param Request $request 当前请求
	 * @return ?TokenClaims 令牌声明，供续签与鉴权读取
	 */
	public static function getRequestClaims( Request $request ): ?TokenClaims {
		$token = static::readRequestToken( $request );
		if ( $token === null ) {
			return null;
		}

		return static::validateToken( $token );
	}

	/**
	 * 取请求令牌：优先 httpOnly cookie，其次 Authorization: Bearer。
	 * cookie 是浏览器路径；Bearer 保留给非浏览器客户端与既有调用方。
	 * @param Request $request 当前请求
	 * @return ?string 请求携带的令牌字符串，缺失返回 null
	 */
	private static function readRequestToken( Request $request ): ?string {
		static::$bearerUsed = false;

		$cookie = $request->getCookie( Cookie::TOKEN_NAME );
		if ( $cookie !== null && $cookie !== '' ) {
			return $cookie;
		}

		$header = $request->getHeader( 'Authorization' );
		if ( $header === null ) {
			return null;
		}
		if ( ! str_starts_with( $header, 'Bearer ' ) ) {
			return null;
		}

		$token = substr( $header, 7 );
		if ( $token === '' ) {
			return null;
		}

		static::$bearerUsed = true;

		return $token;
	}

	/**
	 * 校验令牌格式、过期时间与签名，返回已解析的令牌声明。
	 *
	 * @param string $token 待校验令牌
	 * @return ?TokenClaims 验签通过返回声明对象，格式错误、过期或签名不符返回 null
	 */
	private static function validateToken( string $token ): ?TokenClaims {
		$parts = explode( '|', $token );
		if ( count( $parts ) !== 4 ) {
			return null;
		}
		if ( ! ctype_digit( $parts[0] ) ) {
			return null;
		}
		if ( ! ctype_digit( $parts[1] ) ) {
			return null;
		}
		if ( preg_match( static::VERSION_PATTERN, $parts[2] ) !== 1 ) {
			return null;
		}

		$expiry = (int) $parts[1];
		if ( $expiry <= time() ) {
			return null;
		}

		$payload = $parts[0] . '|' . $parts[1] . '|' . $parts[2];
		if ( ! hash_equals( hash_hmac( 'sha256', $payload, static::$secret ), $parts[3] ) ) {
			return null;
		}

		return new TokenClaims( (int) $parts[0], $expiry, $parts[2] );
	}
}
