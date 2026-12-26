<?php
declare( strict_types=1 );

namespace App\Http;

use RuntimeException;

/**
 * 出站 HTTP 请求：统一 cURL 的选项设置与响应收集。
 *
 * 只负责传输，不解释状态码的业务含义，由调用方决定如何处理错误响应。
 */
final class HttpClient {

	/**
	 * 发起 HTTP 请求。
	 *
	 * @param string $method HTTP 方法，如 GET / POST / PUT
	 * @param string $url 请求地址
	 * @param array{headers?: array<string, string>, body?: string, timeout?: int} $options 请求头、请求体与超时秒数（默认 5）
	 * @return array{status: int, body: string, headers: array<int, string>} 状态码、正文与逐行响应头
	 * @throws RuntimeException 无法初始化 cURL 或传输失败时抛出
	 */
	public static function request( string $method, string $url, array $options = array() ): array {
		$headers         = $options['headers'] ?? array();
		$body            = $options['body'] ?? '';
		$timeout         = $options['timeout'] ?? 5;
		$responseHeaders = array();
		$ch              = curl_init( $url );
		if ( $ch === false ) {
			throw new RuntimeException( 'http_init_failed' );
		}

		$curlOptions = array(
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_HEADERFUNCTION => static function ( $_, string $header ) use ( &$responseHeaders ): int {
				$responseHeaders[] = $header;
				return strlen( $header );
			},
		);

		if ( $headers !== array() ) {
			$lines = array();
			foreach ( $headers as $name => $value ) {
				$lines[] = $name . ': ' . $value;
			}
			$curlOptions[ CURLOPT_HTTPHEADER ] = $lines;
		}

		if ( $body !== '' ) {
			$curlOptions[ CURLOPT_POSTFIELDS ] = $body;
		}

		curl_setopt_array( $ch, $curlOptions );

		$responseBody = curl_exec( $ch );
		$status       = curl_getinfo( $ch, CURLINFO_HTTP_CODE );

		if ( ! is_string( $responseBody ) ) {
			throw new RuntimeException( 'http_request_failed' );
		}

		return array(
			'status'  => (int) $status,
			'body'    => $responseBody,
			'headers' => $responseHeaders,
		);
	}

	/**
	 * 发起 GET 请求。
	 *
	 * @param string $url 请求地址
	 * @param array{headers?: array<string, string>, timeout?: int} $options 请求头与超时秒数（默认 5）
	 * @return array{status: int, body: string, headers: array<int, string>} 状态码、正文与逐行响应头
	 * @throws RuntimeException 无法初始化 cURL 或传输失败时抛出
	 */
	public static function get( string $url, array $options = array() ): array {
		return static::request( 'GET', $url, $options );
	}

	/**
	 * 发起 POST 请求。
	 *
	 * @param string $url 请求地址
	 * @param array{headers?: array<string, string>, body?: string, timeout?: int} $options 请求头、请求体与超时秒数（默认 5）
	 * @return array{status: int, body: string, headers: array<int, string>} 状态码、正文与逐行响应头
	 * @throws RuntimeException 无法初始化 cURL 或传输失败时抛出
	 */
	public static function post( string $url, array $options = array() ): array {
		return static::request( 'POST', $url, $options );
	}
}
