<?php
declare( strict_types=1 );

namespace App\Auth\Social;

use App\Http\HttpClient;
use Exception;
use function wp_cache_get;
use function wp_cache_set;

/**
 * JWKS 端点的抓取与缓存。
 *
 * JWKS 端点地址固定，不接受请求参数；公钥按地址缓存，TTL 取响应的
 * Cache-Control:max-age，缺省 1 小时。不加载 WP 核心，只借用 wp_cache_* 函数层。
 */
final class Jwks {
	private const CACHE_GROUP = 'social_jwks';

	private string $url;

	private string $cacheKey;

	/**
	 * @param string $url JWKS 端点地址
	 */
	public function __construct( string $url ) {
		$this->url      = $url;
		$this->cacheKey = md5( $url );
	}

	/**
	 * 按 kid 取 JWK。
	 *
	 * @param string $kid JWT 头部指定的密钥 ID
	 * @return array<string, mixed> JWK 数组
	 * @throws Exception 缓存与端点都没有匹配公钥时抛出
	 */
	public function get( string $kid ): array {
		$jwks = $this->load();

		foreach ( $jwks['keys'] as $jwk ) {
			if ( ! is_array( $jwk ) ) {
				continue;
			}
			if ( ( $jwk['kid'] ?? null ) !== $kid ) {
				continue;
			}

			return $jwk;
		}

		throw new Exception( 'unknown_kid' );
	}

	/**
	 * 优先读缓存，未命中再请求端点。
	 *
	 * @return array<string, mixed> 含非空 keys 数组的 JWKS
	 * @throws Exception 请求失败或响应格式不合法时抛出
	 */
	private function load(): array {
		$cached = wp_cache_get( $this->cacheKey, static::CACHE_GROUP );
		if ( static::isJwks( $cached ) ) {
			/** @var array<string, mixed> $cached */
			return $cached;
		}

		$response = HttpClient::get( $this->url );
		if ( $response['status'] >= 400 ) {
			throw new Exception( 'jwk_fetch_failed' );
		}

		$jwks = json_decode( $response['body'], true );
		if ( ! static::isJwks( $jwks ) ) {
			throw new Exception( 'jwk_invalid' );
		}

		wp_cache_set( $this->cacheKey, $jwks, static::CACHE_GROUP, $this->cacheTtl( $response['headers'] ) );

		return $jwks;
	}

	/**
	 * 判断一个值是否为可用的 JWKS。
	 *
	 * @param mixed $jwks 待检查的值
	 * @return bool 含非空 keys 数组时为 true
	 */
	private static function isJwks( mixed $jwks ): bool {
		if ( ! is_array( $jwks ) ) {
			return false;
		}
		if ( ! isset( $jwks['keys'] ) ) {
			return false;
		}
		if ( ! is_array( $jwks['keys'] ) ) {
			return false;
		}

		return $jwks['keys'] !== array();
	}

	/**
	 * 从 JWKS 响应的 Cache-Control 中读取缓存时长，缺省 1 小时。
	 *
	 * @param array<int, string> $headers JWKS 响应头
	 * @return int 缓存秒数，下限 60 秒
	 */
	private function cacheTtl( array $headers ): int {
		$ttl = 3600;

		foreach ( $headers as $header ) {
			if ( preg_match( '/max-age=(\d+)/i', (string) $header, $matches ) === 1 ) {
				$ttl = max( 60, (int) $matches[1] );
				break;
			}
		}

		return $ttl;
	}
}
