<?php
declare( strict_types=1 );

namespace App\Cloud\Storage;

use InvalidArgumentException;

/**
 * 阿里云 OSS V4 签名。
 *
 * 照插件 Wnd\Component\CloudObjectStorage\Aliyun 移植，保留 UNSIGNED-PAYLOAD 与
 * content-md5 十六进制转 base64 的约定；签名只在服务端计算，浏览器拿到 headers 后
 * 直接 PUT 文件，不需要暴露 SecretKey。
 *
 * @link https://help.aliyun.com/zh/oss/developer-reference/recommend-to-use-signature-version-4
 */
final class ObjectStorageAliyun extends ObjectStorage {
	/**
	 * @param string               $method  HTTP 方法
	 * @param array<string, string> $headers 请求头
	 * @param array<string, string> $query   查询参数
	 * @return array<string, string> 签名后的请求头
	 */
	#[\Override]
	public function generateHeaders( string $method, array $headers = array(), array $query = array() ): array {
		$method  = strtoupper( $method );
		$headers = array_change_key_case( $headers, CASE_LOWER );

		$info = $this->parseOssInfo( $this->fileUri );
		$host = $this->requireHost( $this->endpoint );

		$defaultHeaders = array(
			'host'                 => $host,
			'x-oss-date'           => gmdate( 'Ymd\THis\Z' ),
			'x-oss-content-sha256' => 'UNSIGNED-PAYLOAD',
		);
		$headers = array_merge( $defaultHeaders, $headers );

		if ( isset( $headers['content-md5'] ) && $headers['content-md5'] !== '' ) {
			$headers['content-md5'] = base64_encode( (string) hex2bin( $headers['content-md5'] ) );
		}

		$resourcePath = '/' . $info['bucket'] . '/' . $info['object'];
		$signature    = $this->generateV4Signature( $method, $info['region'], $resourcePath, $headers, $query );
		$headers['authorization'] = $signature['authorization'];

		return $headers;
	}

	/**
	 * 私有读链接：按 V4 签名规则把凭证放进查询参数。
	 *
	 * @param int                   $expires 有效期（秒）
	 * @param array<string, string> $query   附加查询参数
	 * @param bool                  $internal 是否替换为内网节点
	 * @return string 签名后的访问链接
	 */
	#[\Override]
	public function buildSignedUrl( int $expires = 0, array $query = array(), bool $internal = false ): string {
		if ( $expires <= 0 ) {
			return $this->fileUri;
		}

		$url  = $internal ? str_replace( '.aliyuncs.com', '-internal.aliyuncs.com', $this->fileUri ) : $this->fileUri;
		$info = $this->parseOssInfo( $this->fileUri );
		$host = $this->requireHost( $url );

		$date       = gmdate( 'Ymd' );
		$ossDate    = gmdate( 'Ymd\THis\Z' );
		$resourcePath = '/' . $info['bucket'] . '/' . $info['object'];
		$headers    = array( 'host' => $host );

		$defaultQuery = array(
			'x-oss-date'               => $ossDate,
			'x-oss-additional-headers' => 'host',
			'x-oss-signature-version'  => 'OSS4-HMAC-SHA256',
			'x-oss-credential'         => $this->secretId . '/' . $date . '/' . $info['region'] . '/oss/aliyun_v4_request',
		);
		$query                = array_merge( $defaultQuery, $query );
		$query['x-oss-expires'] = $expires;

		$signature = $this->generateV4Signature( 'GET', $info['region'], $resourcePath, $headers, $query );
		$query['x-oss-signature'] = $signature['signature'];

		return $url . '?' . http_build_query( $query );
	}

	/**
	 * V4 签名：Canonical Request -> StringToSign -> Signature -> Authorization。
	 *
	 * @param string               $method       HTTP 方法
	 * @param string               $region       存储区域
	 * @param string               $resourcePath /bucket/object
	 * @param array<string, string> $headers      请求头
	 * @param array<string, string> $query        查询参数
	 * @return array{authorization: string, signature: string} 完整授权头与签名串
	 */
	private function generateV4Signature( string $method, string $region, string $resourcePath, array $headers, array $query ): array {
		$headers = array_change_key_case( $headers, CASE_LOWER );
		$method  = strtoupper( $method );
		ksort( $headers, SORT_NATURAL | SORT_FLAG_CASE );
		ksort( $query, SORT_NATURAL | SORT_FLAG_CASE );

		$canonicalQueryString = $this->buildCanonicalQueryString( $query );
		$additionalHeaders    = isset( $headers['content-length'] ) ? 'content-length;host' : 'host';
		$canonicalHeaders     = '';
		foreach ( $headers as $key => $value ) {
			$canonicalHeaders .= strtolower( $key ) . ':' . trim( $value ) . "\n";
		}

		$canonicalRequest = $method . "\n" . $resourcePath . "\n" . $canonicalQueryString . "\n"
			. $canonicalHeaders . "\n" . $additionalHeaders . "\n" . 'UNSIGNED-PAYLOAD';

		$datetime     = $headers['x-oss-date'] ?? $query['x-oss-date'] ?? '';
		$date         = substr( $datetime, 0, 8 );
		$algorithm    = 'OSS4-HMAC-SHA256';
		$scope        = $date . '/' . $region . '/oss/aliyun_v4_request';
		$stringToSign = $algorithm . "\n" . $datetime . "\n" . $scope . "\n" . hash( 'sha256', $canonicalRequest );

		$signature     = $this->calculateSignature( $date, $region, $stringToSign );
		$authorization = $algorithm . ' Credential=' . $this->secretId . '/' . $scope
			. ',AdditionalHeaders=' . $additionalHeaders . ',Signature=' . $signature;

		return array( 'authorization' => $authorization, 'signature' => $signature );
	}

	/**
	 * 查询参数按 rawurlencode 后字典序拼成 Canonical Query String。
	 *
	 * @param array<string, string> $query 查询参数
	 * @return string 规范化查询串
	 */
	private function buildCanonicalQueryString( array $query ): string {
		$encoded = array();
		foreach ( $query as $key => $value ) {
			$encoded[ rawurlencode( $key ) ] = rawurlencode( (string) $value );
		}
		ksort( $encoded );

		$pairs = array();
		foreach ( $encoded as $key => $value ) {
			$pairs[] = $value === '' ? $key : $key . '=' . $value;
		}

		return implode( '&', $pairs );
	}

	/**
	 * 逐级派生 V4 密钥并计算签名。
	 *
	 * @param string $date         日期，格式 Ymd
	 * @param string $region       存储区域
	 * @param string $stringToSign 待签字符串
	 * @return string 十六进制签名
	 */
	private function calculateSignature( string $date, string $region, string $stringToSign ): string {
		$key = hash_hmac( 'sha256', $date, 'aliyun_v4' . $this->secretKey, true );
		$key = hash_hmac( 'sha256', $region, $key, true );
		$key = hash_hmac( 'sha256', 'oss', $key, true );
		$key = hash_hmac( 'sha256', 'aliyun_v4_request', $key, true );

		return bin2hex( hash_hmac( 'sha256', $stringToSign, $key, true ) );
	}

	/**
	 * 从 OSS URL 解析 bucket / region / object。
	 *
	 * @param string $url 文件 URI
	 * @return array{bucket: string, region: string, object: string}
	 */
	private function parseOssInfo( string $url ): array {
		$matched = preg_match( '#https://([^.]+)\.oss-([^.]+)\.aliyuncs\.com(?:/(.*))?$#', $url, $matches ) === 1;
		if ( ! $matched ) {
			throw new InvalidArgumentException( 'Unsupported Aliyun OSS endpoint' );
		}

		return array(
			'bucket' => $matches[1],
			'region' => $matches[2],
			'object' => $matches[3] ?? '',
		);
	}
}
