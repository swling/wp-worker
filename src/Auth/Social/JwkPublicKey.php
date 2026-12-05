<?php
declare( strict_types=1 );

namespace App\Auth\Social;

use Exception;

/**
 * JWK 公钥参数到 PEM 的转换，只处理 RSA 密钥。
 *
 * 与 JWKS 抓取和 JWT 校验分开：本类只做无状态的数据格式转换。
 */
final class JwkPublicKey {
	/**
	 * 把 JWK 的 n / e 转成 OpenSSL 可接受的 PEM 公钥。
	 *
	 * @param array<string, mixed> $jwk JWK 数组
	 * @return string PEM 格式公钥
	 * @throws Exception RSA 参数缺失或编码非法时抛出
	 */
	public static function pem( array $jwk ): string {
		if ( ! isset( $jwk['n'] ) ) {
			throw new Exception( 'jwk_missing_rsa_key' );
		}
		if ( ! isset( $jwk['e'] ) ) {
			throw new Exception( 'jwk_missing_rsa_key' );
		}
		if ( ! is_string( $jwk['n'] ) ) {
			throw new Exception( 'jwk_missing_rsa_key' );
		}
		if ( ! is_string( $jwk['e'] ) ) {
			throw new Exception( 'jwk_missing_rsa_key' );
		}

		$modulus  = static::base64UrlDecode( $jwk['n'] );
		$exponent = static::base64UrlDecode( $jwk['e'] );

		$modulus  = "\x00" . $modulus;
		$modulus  = pack( 'Ca*a*', 0x02, static::asn1Length( strlen( $modulus ) ), $modulus );
		$exponent = pack( 'Ca*a*', 0x02, static::asn1Length( strlen( $exponent ) ), $exponent );

		$sequence  = $modulus . $exponent;
		$sequence  = pack( 'Ca*a*', 0x30, static::asn1Length( strlen( $sequence ) ), $sequence );
		$bitString = "\x00" . $sequence;
		$bitString = pack( 'Ca*a*', 0x03, static::asn1Length( strlen( $bitString ) ), $bitString );

		$rsaOid   = pack( 'H*', '300D06092A864886F70D0101010500' );
		$sequence = $rsaOid . $bitString;
		$sequence = pack( 'Ca*a*', 0x30, static::asn1Length( strlen( $sequence ) ), $sequence );

		return "-----BEGIN PUBLIC KEY-----\r\n"
			. chunk_split( base64_encode( $sequence ), 64, "\r\n" )
			. "-----END PUBLIC KEY-----\r\n";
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

	/**
	 * ASN.1 长度编码。
	 *
	 * @param int $length 字节长度
	 * @return string DER 长度字段
	 */
	private static function asn1Length( int $length ): string {
		if ( $length < 0x80 ) {
			return chr( $length );
		}

		$temp = ltrim( pack( 'N', $length ), "\x00" );

		return chr( 0x80 | strlen( $temp ) ) . $temp;
	}
}
