<?php
declare( strict_types=1 );

namespace App\Auth\Social;

use Exception;

/**
 * 第三方 ID Token 验签：仅支持 RS256，公钥由 Jwks 提供。
 *
 * 只做通用校验：签名、签发方、audience 与过期时间；第三方平台独有的参数由
 * 调用方接口提供。本类不认识 WordPress，也不关心响应形态。
 */
final class Verifier {
	private Jwks $jwks;

	/** @var array<int, string> */
	private array $issuers;

	private ?string $audience;

	/**
	 * @param Jwks $jwks JWKS 读取对象
	 * @param array<int, string> $issuers 允许的签发方列表
	 * @param ?string $audience 期望的 audience；null 表示不校验
	 */
	public function __construct( Jwks $jwks, array $issuers, ?string $audience = null ) {
		$this->jwks     = $jwks;
		$this->issuers  = $issuers;
		$this->audience = $audience;
	}

	/**
	 * 验签并校验 claims，返回已解码的 payload。
	 *
	 * @param string $idToken 第三方下发的 ID Token
	 * @return array<string, mixed> 解码后的 claims
	 * @throws Exception 格式、签名、签发方、audience 或有效期不合法时抛出
	 */
	public function verify( string $idToken ): array {
		$parts = explode( '.', $idToken );
		if ( count( $parts ) !== 3 ) {
			throw new Exception( 'invalid_token_format' );
		}

		$header  = $this->decodeSegment( $parts[0] );
		$payload = $this->decodeSegment( $parts[1] );

		if ( ( $header['alg'] ?? '' ) !== 'RS256' ) {
			throw new Exception( 'unsupported_algorithm' );
		}
		if ( ! isset( $header['kid'] ) ) {
			throw new Exception( 'missing_kid' );
		}
		if ( ! is_string( $header['kid'] ) ) {
			throw new Exception( 'missing_kid' );
		}

		$jwk       = $this->jwks->get( $header['kid'] );
		$signature = static::base64UrlDecode( $parts[2] );
		$verified  = openssl_verify(
			$parts[0] . '.' . $parts[1],
			$signature,
			JwkPublicKey::pem( $jwk ),
			OPENSSL_ALGO_SHA256
		);

		if ( $verified !== 1 ) {
			throw new Exception( 'invalid_signature' );
		}

		$now = time();
		if ( ! isset( $payload['exp'] ) ) {
			throw new Exception( 'expired_token' );
		}
		if ( (int) $payload['exp'] < $now ) {
			throw new Exception( 'expired_token' );
		}
		if ( ! in_array( $payload['iss'] ?? null, $this->issuers, true ) ) {
			throw new Exception( 'invalid_issuer' );
		}
		if ( ! $this->audienceMatches( $payload['aud'] ?? null ) ) {
			throw new Exception( 'invalid_audience' );
		}

		return $payload;
	}

	/**
	 * 校验 audience：字符串须相等，数组须包含期望值。
	 *
	 * @param mixed $audience claims 中的 aud
	 * @return bool 是否匹配
	 */
	private function audienceMatches( mixed $audience ): bool {
		if ( $this->audience === null ) {
			return true;
		}
		if ( is_array( $audience ) ) {
			return in_array( $this->audience, $audience, true );
		}

		return $audience === $this->audience;
	}

	/**
	 * 解码 JWT 的一段为关联数组。
	 *
	 * @param string $segment Base64URL 编码的 JSON 段
	 * @return array<string, mixed> 解码后的关联数组
	 * @throws Exception 不是 JSON 对象时抛出
	 */
	private function decodeSegment( string $segment ): array {
		$data = json_decode( static::base64UrlDecode( $segment ), true );

		if ( ! is_array( $data ) ) {
			throw new Exception( 'invalid_token_segment' );
		}

		return $data;
	}

	/**
	 * Base64URL 解码。
	 *
	 * @param string $data Base64URL 字符串
	 * @return string 二进制数据
	 * @throws Exception 编码非法时抛出
	 */
	private static function base64UrlDecode( string $data ): string {
		$remainder = strlen( $data ) % 4;
		if ( $remainder !== 0 ) {
			$data .= str_repeat( '=', 4 - $remainder );
		}

		$decoded = base64_decode( strtr( $data, '-_', '+/' ), true );
		if ( $decoded === false ) {
			throw new Exception( 'invalid_base64url' );
		}

		return $decoded;
	}
}
