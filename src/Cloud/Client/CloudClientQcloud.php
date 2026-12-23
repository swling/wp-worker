<?php
declare( strict_types=1 );

namespace App\Cloud\Client;

use Exception;

/**
 * 腾讯云 API 3.0 签名助手：移植自 wnd-frontend 的 Wnd\Component\CloudClient\Qcloud。
 */
final class CloudClientQcloud extends CloudClient {
	/** @var string 签名算法 */
	private string $algorithm = 'TC3-HMAC-SHA256';

	/** @var string 服务名，由请求域名首段解析 */
	private string $service = '';

	#[\Override]
	protected function generateAuthorization(): string {
		$this->setHeaders();

		$this->service   = $this->getService();
		$signature       = $this->genSignature();
		$date            = gmdate( 'Y-m-d', (int) $this->timestamp );
		$credentialScope = $date . '/' . $this->service . '/tc3_request';
		$signedHeaders   = $this->parseHeaders()['signedHeaders'];

		return $this->algorithm . ' Credential=' . $this->secretId . '/' . $credentialScope
			. ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
	}

	/**
	 * 补充公共请求头。
	 * @return void 无返回值
	 */
	private function setHeaders(): void {
		$this->headers['Content-Type']   = $this->headers['Content-Type'] ?? 'application/json; charset=utf-8';
		$this->headers['X-TC-Timestamp'] = (string) (int) $this->timestamp;
	}

	/**
	 * 根据请求节点域名解析服务名：sms.tencentcloudapi.com → sms。
	 * @return string 服务名
	 */
	private function getService(): string {
		$parts = explode( '.', $this->host );

		return $parts[0];
	}

	/**
	 * 生成 TC3-HMAC-SHA256 签名。
	 * @return string 签名十六进制串
	 */
	private function genSignature(): string {
		$date          = gmdate( 'Y-m-d', (int) $this->timestamp );
		$secretDate    = hash_hmac( 'SHA256', $date, 'TC3' . $this->secretKey, true );
		$secretService = hash_hmac( 'SHA256', $this->service, $secretDate, true );
		$secretSigning = hash_hmac( 'SHA256', 'tc3_request', $secretService, true );

		return hash_hmac( 'SHA256', $this->buildStringToSign(), $secretSigning );
	}

	/**
	 * 构造待签名字符串。
	 * @return string 待签名字符串
	 */
	private function buildStringToSign(): string {
		$date                   = gmdate( 'Y-m-d', $this->timestamp );
		$credentialScope        = $date . '/' . $this->service . '/tc3_request';
		$hashedCanonicalRequest = hash( 'SHA256', $this->buildCanonicalRequestString() );

		return $this->algorithm . "\n" . (int) $this->timestamp . "\n" . $credentialScope . "\n" . $hashedCanonicalRequest;
	}

	/**
	 * 构造规范请求串。
	 * @return string 规范请求串
	 */
	private function buildCanonicalRequestString(): string {
		$headers = $this->parseHeaders();

		return $this->method . "\n/\n" . $this->queryString . "\n"
			. $headers['CanonicalHeaders'] . "\n"
			. $headers['signedHeaders'] . "\n"
			. hash( 'SHA256', is_string( $this->body ) ? $this->body : '' );
	}

	/**
	 * 解析 headers 生成 signedHeaders 与 CanonicalHeaders。
	 * @return array{signedHeaders: string, CanonicalHeaders: string} 签名头描述
	 */
	private function parseHeaders(): array {
		$list = array();
		foreach ( $this->headers as $name => $value ) {
			if ( empty( $value ) || stripos( (string) $name, 'x-tc-' ) === 0 ) {
				continue;
			}
			$lowerName        = strtolower( (string) $name );
			$list[ $lowerName ] = $lowerName . ':' . $value;
		}
		ksort( $list );

		return array(
			'signedHeaders'    => implode( ';', array_keys( $list ) ),
			'CanonicalHeaders' => implode( "\n", array_values( $list ) ) . "\n",
		);
	}

	/**
	 * 核查腾讯云响应中的 Error 节点。
	 * @link https://cloud.tencent.com/document/api/271/35512
	 * @param array<string, mixed> $responseBody 解码后的响应
	 * @return void 无返回值
	 * @throws Exception 业务返回错误时抛出
	 */
	#[\Override]
	protected static function checkResponse( array $responseBody ): void {
		$error = $responseBody['Response']['Error'] ?? null;
		if ( is_array( $error ) ) {
			throw new Exception( (string) ( $error['Code'] ?? '' ) . ':' . (string) ( $error['Message'] ?? '' ) );
		}
	}
}
