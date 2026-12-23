<?php
declare( strict_types=1 );

namespace App\Cloud\Client;

use Exception;

/**
 * 阿里云 RPC 签名助手：移植自 wnd-frontend 的 Wnd\Component\CloudClient\Aliyun。
 * RPC 签名鉴权包含在请求 body 而非 headers 中，故 generateAuthorization 返回空串。
 */
final class CloudClientAliyun extends CloudClient {
	#[\Override]
	protected function generateAuthorization(): string {
		return '';
	}

	/**
	 * RPC 签名在请求体中，发送前先生成带签名的请求体。
	 * @return array{status: int, body: string, headers: array<int, string>} 原始响应
	 */
	#[\Override]
	protected function executeRequest(): array {
		$this->body = $this->generateRequestBody();

		return parent::executeRequest();
	}

	/**
	 * 拼接公共参数与业务参数并生成签名。
	 * @link https://www.alibabacloud.com/help/zh/doc-detail/28761.htm#d7e57
	 * @return string form-urlencoded 请求体
	 */
	private function generateRequestBody(): string {
		$apiParams = array_merge(
			array(
				'SignatureMethod'  => 'HMAC-SHA1',
				'SignatureNonce'   => uniqid( (string) mt_rand( 0, 0xffff ), true ),
				'SignatureVersion' => '1.0',
				'AccessKeyId'      => $this->secretId,
				'Timestamp'        => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'Format'           => 'JSON',
			),
			is_array( $this->body ) ? $this->body : array()
		);
		ksort( $apiParams );

		$sortedQueryString = '';
		foreach ( $apiParams as $key => $value ) {
			$sortedQueryString .= '&' . $this->encode( (string) $key ) . '=' . $this->encode( (string) $value );
		}

		$stringToSign = $this->method . '&%2F&' . $this->encode( substr( $sortedQueryString, 1 ) );
		$signature    = base64_encode( hash_hmac( 'sha1', $stringToSign, $this->secretKey . '&', true ) );

		return 'Signature=' . $this->encode( $signature ) . $sortedQueryString;
	}

	/**
	 * 阿里云 RPC 签名编码。
	 * @param string $value 待编码字符串
	 * @return string 编码后的字符串
	 */
	private function encode( string $value ): string {
		return str_replace( array( '+', '*', '%7E' ), array( '%20', '%2A', '~' ), urlencode( $value ) );
	}

	/**
	 * 核查阿里云 RPC 响应码。
	 * @link https://help.aliyun.com/zh/sdk/product-overview/rpc-mechanism#section-ugl-kl6-nip
	 * @param array<string, mixed> $responseBody 解码后的响应
	 * @return void 无返回值
	 * @throws Exception 业务返回错误时抛出
	 */
	#[\Override]
	protected static function checkResponse( array $responseBody ): void {
		$code = (string) ( $responseBody['Code'] ?? 'OK' );
		if ( $code !== 'OK' && $code !== '200' ) {
			throw new Exception( $code . ':' . (string) ( $responseBody['Message'] ?? '' ) );
		}
	}
}
