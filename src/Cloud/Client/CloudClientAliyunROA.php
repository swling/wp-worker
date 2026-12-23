<?php
declare( strict_types=1 );

namespace App\Cloud\Client;

use Exception;

/**
 * 阿里云 ROA 签名助手：移植自 wnd-frontend 的 Wnd\Component\CloudClient\AliyunROA。
 */
final class CloudClientAliyunROA extends CloudClient {
	/** @var string 规范化请求头分隔符 */
	private const HEADER_SEPARATOR = "\n";

	#[\Override]
	protected function generateAuthorization(): string {
		$this->setHeaders();

		return 'acs ' . $this->secretId . ':' . $this->genSignature();
	}

	/**
	 * 补充公共请求头；阿里云不同产品的 headers 各不相同，以传参为准。
	 * @return void 无返回值
	 */
	private function setHeaders(): void {
		$this->headers['Content-Type']           = $this->headers['Content-Type'] ?? 'application/json';
		$this->headers['Date']                   = gmdate( 'D, j M Y G:i:s T' );
		$this->headers['Accept']                 = 'application/json';
		$this->headers['x-acs-signature-method'] = 'HMAC-SHA1';
		$this->headers['x-acs-signature-nonce']  = uniqid();
	}

	/**
	 * 生成 ROA 签名。
	 * @return string Base64 签名
	 */
	private function genSignature(): string {
		return base64_encode( hash_hmac( 'sha1', $this->roaString(), $this->secretKey, true ) );
	}

	/**
	 * 构造待签名字符串。
	 * @return string 待签名字符串
	 */
	private function roaString(): string {
		return static::headerString( $this->method, $this->headers ) . static::resourceString( $this->url );
	}

	/**
	 * 构造规范化请求头串。
	 * @param string $method HTTP 方法
	 * @param array<string, mixed> $headers 请求头
	 * @return string 规范化请求头串
	 */
	private static function headerString( string $method, array $headers ): string {
		$separator = static::HEADER_SEPARATOR;
		$string    = $method . $separator;
		$string   .= (string) ( $headers['Accept'] ?? '' ) . $separator;
		$string   .= (string) ( $headers['Content-MD5'] ?? '' ) . $separator;
		$string   .= (string) ( $headers['Content-Type'] ?? '' ) . $separator;
		$string   .= (string) ( $headers['Date'] ?? '' ) . $separator;
		$string   .= static::acsHeaderString( $headers );

		return $string;
	}

	/**
	 * 构造 x-acs- 开头的规范化请求头。
	 * @param array<string, mixed> $headers 请求头
	 * @return string 规范化请求头串
	 */
	private static function acsHeaderString( array $headers ): string {
		$list = array();
		foreach ( $headers as $headerKey => $headerValue ) {
			$key = strtolower( (string) $headerKey );
			if ( strncmp( $key, 'x-acs-', 6 ) === 0 ) {
				$list[ $key ] = $headerValue;
			}
		}
		ksort( $list );

		$string = '';
		foreach ( $list as $sortMapKey => $sortMapValue ) {
			$string .= $sortMapKey . ':' . $sortMapValue . static::HEADER_SEPARATOR;
		}

		return $string;
	}

	/**
	 * 构造资源路径与查询串。
	 * @param string $uri 请求地址
	 * @return string 资源串
	 */
	private static function resourceString( string $uri ): string {
		$parsed = parse_url( $uri );
		if ( ! is_array( $parsed ) ) {
			return '';
		}
		$path = (string) ( $parsed['path'] ?? '' );
		if ( isset( $parsed['query'] ) ) {
			return $path . '?' . rawurldecode( (string) $parsed['query'] );
		}

		return $path;
	}

	/**
	 * 核查阿里云 ROA 响应码；签名等基础错误响应不含 code 字段。
	 * @link https://help.aliyun.com/document_detail/315525.html#section-x9t-xmq-5iu
	 * @param array<string, mixed> $responseBody 解码后的响应
	 * @return void 无返回值
	 * @throws Exception 业务返回错误时抛出
	 */
	#[\Override]
	protected static function checkResponse( array $responseBody ): void {
		if ( (int) ( $responseBody['code'] ?? 0 ) !== 200 ) {
			throw new Exception( (string) ( $responseBody['Code'] ?? '' ) . ':' . (string) ( $responseBody['Message'] ?? '' ) );
		}
	}
}
