<?php
declare( strict_types=1 );

namespace App\Cloud\Client;

use Exception;

/**
 * 百度云平台产品签名助手：移植自 wnd-frontend 的 Wnd\Component\CloudClient\BaiduBce。
 */
final class CloudClientBaiduBce extends CloudClient {
	/** @var int 签名有效期（秒） */
	private int $expiration = 1800;

	#[\Override]
	protected function generateAuthorization(): string {
		$this->setHeaders();

		// 百度云特殊规定：时间戳采用 UTC 时间串。
		$this->timestamp = gmdate( 'Y-m-d\TH:i:s\Z' );

		$signature = $this->genSignature();

		return 'bce-auth-v1/' . $this->secretId . '/' . $this->timestamp . '/' . $this->expiration
			. '/' . $this->getsignedHeaders() . '/' . $signature;
	}

	/**
	 * 补充公共请求头。
	 * @return void 无返回值
	 */
	private function setHeaders(): void {
		$this->headers['Content-Type'] = $this->headers['Content-Type'] ?? 'application/json; charset=utf-8';
	}

	/**
	 * 生成 BCE 签名。
	 * @return string 十六进制签名
	 * @throws Exception 请求方法或路径为空
	 */
	private function genSignature(): string {
		if ( empty( $this->method ) ) {
			throw new Exception( 'method is null or empty' );
		}

		$signingKey = $this->genSigningKey();
		$authStr    = $this->method . "\n" . $this->getCanonicalURI() . "\n"
			. $this->getCanonicalQueryString() . "\n" . $this->getCanonicalHeaders();

		return $this->sha256( $signingKey, $authStr );
	}

	/**
	 * 生成派生密钥。
	 * @link https://cloud.baidu.com/doc/Reference/s/njwvz1yfu#%E4%BB%BB%E5%8A%A1%E4%B8%89%EF%BC%9A%E7%94%9F%E6%88%90%E6%B4%BE%E7%94%9F%E5%AF%86%E9%92%A5signingkey
	 * @return string 派生密钥
	 */
	private function genSigningKey(): string {
		$authStr = 'bce-auth-v1/' . $this->secretId . '/' . $this->timestamp . '/' . $this->expiration;

		return $this->sha256( $this->secretKey, $authStr );
	}

	/**
	 * 规范化 URI。
	 * @link https://cloud.baidu.com/doc/Reference/s/njwvz1yfu#2-canonicaluri
	 * @return string 规范化 URI
	 * @throws Exception 路径为空
	 */
	private function getCanonicalURI(): string {
		if ( empty( $this->path ) ) {
			throw new Exception( 'path is null or empty' );
		}

		return $this->dataEncode( $this->path, true );
	}

	/**
	 * 规范化查询串。
	 * @link https://cloud.baidu.com/doc/Reference/s/njwvz1yfu#3-canonicalquerystring
	 * @return string 规范化查询串
	 */
	private function getCanonicalQueryString(): string {
		parse_str( $this->queryString, $queryString );
		$items = array();
		foreach ( $queryString as $key => $value ) {
			if ( empty( $key ) || strtolower( (string) $key ) === 'authorization' ) {
				continue;
			}
			$items[] = $this->dataEncode( (string) $key, false ) . '=' . $this->dataEncode( (string) $value, false );
		}
		ksort( $items );

		return implode( '&', $items );
	}

	/**
	 * 获取规范化请求头串。
	 * @return string 规范化请求头串
	 */
	private function getCanonicalHeaders(): string {
		return $this->parseHeaders()['CanonicalHeaders'];
	}

	/**
	 * 获取参与签名的请求头名列表。
	 * @return string 分号分隔的请求头名
	 */
	private function getsignedHeaders(): string {
		return $this->parseHeaders()['signedHeaders'];
	}

	/**
	 * 解析 headers 生成 signedHeaders 与 CanonicalHeaders。
	 * @link https://cloud.baidu.com/doc/Reference/s/njwvz1yfu#4-canonicalheaders
	 * @return array{signedHeaders: string, CanonicalHeaders: string} 签名头描述
	 */
	private function parseHeaders(): array {
		$list = array();
		foreach ( $this->headers as $key => $value ) {
			if ( empty( $value ) || stripos( (string) $key, 'x-bce-' ) === 0 ) {
				continue;
			}
			$lowerKey         = strtolower( $this->dataEncode( (string) $key, false ) );
			$encodedValue     = $this->dataEncode( trim( (string) $value ), false );
			$list[ $lowerKey ] = $lowerKey . ':' . $encodedValue;
		}
		ksort( $list );

		return array(
			'signedHeaders'    => implode( ';', array_keys( $list ) ),
			'CanonicalHeaders' => implode( "\n", array_values( $list ) ),
		);
	}

	/**
	 * HMAC-SHA256 摘要。
	 * @param string $key 密钥
	 * @param string $data 数据
	 * @return string 十六进制摘要
	 */
	private function sha256( string $key, string $data ): string {
		return hash_hmac( 'sha256', $data, $key );
	}

	/**
	 * 百度云 URI 与请求头编码。
	 * @param string $data 待编码字符串
	 * @param bool $isPath 是否路径段
	 * @return string 编码后的字符串
	 */
	private function dataEncode( string $data, bool $isPath ): string {
		if ( empty( $data ) ) {
			return '';
		}
		$encoding = mb_detect_encoding( $data, array( 'ASCII', 'UTF-8', 'GB2312', 'GBK', 'BIG5' ) );
		if ( $encoding !== false && $encoding !== 'UTF-8' ) {
			$data = mb_convert_encoding( $data, 'utf-8', $encoding );
		}
		$encoded = rawurlencode( $data );
		if ( $isPath ) {
			$encoded = str_replace( '%2F', '/', $encoded );
		}

		return $encoded;
	}

	/**
	 * 核查百度云响应错误。
	 * @link https://cloud.baidu.com/doc/NLP/s/Bk6z52e59
	 * @param array<string, mixed> $responseBody 解码后的响应
	 * @return void 无返回值
	 * @throws Exception 业务返回错误时抛出
	 */
	#[\Override]
	protected static function checkResponse( array $responseBody ): void {
		if ( isset( $responseBody['error_code'] ) ) {
			throw new Exception( (string) ( $responseBody['error_msg'] ?? '' ) );
		}
	}
}
