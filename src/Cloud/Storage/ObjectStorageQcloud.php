<?php
declare( strict_types=1 );

namespace App\Cloud\Storage;

/**
 * 腾讯云 COS 签名。
 *
 * 照插件 Wnd\Component\CloudObjectStorage\Qcloud 移植，保留 q-sign-algorithm=sha1
 * 的签名格式；content-md5 同样接收 32 位十六进制字符串并转成 base64 参与签名。
 *
 * @link https://cloud.tencent.com/document/product/436/7778
 */
final class ObjectStorageQcloud extends ObjectStorage {
	/**
	 * @param string               $method  HTTP 方法
	 * @param array<string, string> $headers 请求头
	 * @param array<string, string> $query   查询参数
	 * @return array<string, string> 签名后的请求头
	 */
	#[\Override]
	public function generateHeaders( string $method, array $headers = array(), array $query = array() ): array {
		$headers = array_change_key_case( $headers, CASE_LOWER );

		if ( isset( $headers['content-md5'] ) && $headers['content-md5'] !== '' ) {
			$headers['content-md5'] = base64_encode( (string) hex2bin( $headers['content-md5'] ) );
		}

		$headers['authorization'] = $this->buildAuthorization( $method, 3600, $headers );

		return $headers;
	}

	/**
	 * 私有读链接：签名放进 URL 的 sign 查询参数。
	 *
	 * @param int                   $expires 有效期（秒）
	 * @param array<string, string> $query   附加查询参数
	 * @param bool                  $internal 腾讯云自动解析内网，参数保留兼容基类
	 * @return string 访问链接
	 */
	#[\Override]
	public function buildSignedUrl( int $expires = 0, array $query = array(), bool $internal = false ): string {
		if ( $expires <= 0 ) {
			return $this->fileUri;
		}

		$signature = $this->buildAuthorization( 'GET', $expires, array(), $query );
		$sign      = 'sign=' . rawurlencode( $signature );

		if ( $query === array() ) {
			return $this->fileUri . '?' . $sign;
		}

		return $this->fileUri . '?' . urldecode( http_build_query( $query ) ) . '&' . $sign;
	}

	/**
	 * 生成 q-sign-algorithm=sha1 授权串。
	 *
	 * @param string               $method  HTTP 方法
	 * @param int                  $expires 有效期（秒）
	 * @param array<string, string> $headers 参与签名的请求头
	 * @param array<string, string> $query   参与签名的查询参数
	 * @return string 授权串
	 */
	private function buildAuthorization( string $method, int $expires, array $headers, array $query = array() ): string {
		$now        = time();
		$keyTime    = $now . ';' . ( $now + $expires );
		$signKey    = hash_hmac( 'sha1', $keyTime, $this->secretKey );
		$queryParts = $this->parseArrayToSign( $query );
		$headerParts = $this->parseArrayToSign( $headers );

		$httpString   = strtolower( $method ) . "\n" . urldecode( $this->objectPath ) . "\n"
			. $queryParts['parameters'] . "\n" . $headerParts['parameters'] . "\n";
		$stringToSign = "sha1\n" . $keyTime . "\n" . sha1( $httpString ) . "\n";
		$signature    = hash_hmac( 'sha1', $stringToSign, $signKey );

		return 'q-sign-algorithm=sha1&q-ak=' . $this->secretId
			. '&q-sign-time=' . $keyTime
			. '&q-key-time=' . $keyTime
			. '&q-header-list=' . $headerParts['list']
			. '&q-url-param-list=' . $queryParts['list']
			. '&q-signature=' . $signature;
	}

	/**
	 * 把请求头或查询参数转成签名用的有序列表与拼接串。
	 *
	 * @param array<string, string> $data 请求头或查询参数
	 * @return array{list: string, parameters: string}
	 */
	private function parseArrayToSign( array $data ): array {
		$items = array();
		foreach ( $data as $key => $value ) {
			$key              = strtolower( urlencode( $key ) );
			$items[ $key ]    = $key . '=' . urlencode( $value );
		}
		ksort( $items );

		return array(
			'list'       => implode( ';', array_keys( $items ) ),
			'parameters' => implode( '&', array_values( $items ) ),
		);
	}
}
