<?php
declare( strict_types=1 );

namespace App\Cloud\Storage;

use App\Http\HttpClient;
use InvalidArgumentException;
use RuntimeException;

/**
 * 对象存储签名与删除协议基类：不代传文件。
 *
 * 从插件 Wnd\Component\CloudObjectStorage\CloudObjectStorage 移植，去掉了服务器中转
 * 上传（本项目只走浏览器直传），保留对象路径与文件 URI 的统一口径：
 * - objectPath：以 / 开头的对象相对路径，由调用方传入；
 * - fileUri：endpoint + objectPath，浏览器 PUT 的目标地址。
 * deleteFile / deleteBatch 为服务端同步删除原语，两家厂商协议一致，由基类统一实现。
 */
abstract class ObjectStorage {
	protected readonly string $secretId;
	protected readonly string $secretKey;
	protected readonly string $endpoint;

	/** 对象相对路径，以 / 开头。 */
	protected string $objectPath = '';

	/** 文件完整 URI：endpoint + objectPath。 */
	protected string $fileUri = '';

	/**
	 * @param string $secretId 云平台 AccessKey ID
	 * @param string $secretKey 云平台 AccessKey Secret
	 * @param string $endpoint 存储节点完整 URL（含 https://）
	 */
	public function __construct( string $secretId, string $secretKey, string $endpoint ) {
		$this->secretId  = $secretId;
		$this->secretKey = $secretKey;
		$this->endpoint  = rtrim( $endpoint, '/' );
	}

	/**
	 * 设置对象路径并同步刷新文件 URI。
	 *
	 * @param string $objectPath 以 / 开头或裸写的文件相对路径
	 * @return void
	 */
	public function setObjectPath( string $objectPath ): void {
		$this->objectPath = '/' . trim( $objectPath, '/' );
		$this->fileUri    = $this->endpoint . $this->objectPath;
	}

	/**
	 * @return string 当前对象相对路径
	 */
	public function getObjectPath(): string {
		return $this->objectPath;
	}

	/**
	 * @return string 浏览器直传的目标地址
	 */
	public function getFileUri(): string {
		return $this->fileUri;
	}

	/**
	 * 生成请求签名 headers；content-md5 入参为 32 位十六进制字符串。
	 *
	 * @param string               $method  HTTP 方法，PUT / DELETE / GET
	 * @param array<string, string> $headers 参与签名的请求头
	 * @param array<string, string> $query   参与签名的查询参数
	 * @return array<string, string> 可直接交给浏览器发送的 headers
	 */
	abstract public function generateHeaders( string $method, array $headers = array(), array $query = array() ): array;

	/**
	 * 生成私有读链接；expires 为 0 时返回不带签名的文件 URI。
	 *
	 * @param int                   $expires 有效期（秒）
	 * @param array<string, string> $query   附加查询参数
	 * @param bool                  $internal 是否使用内网节点（阿里云）
	 * @return string 访问链接
	 */
	abstract public function buildSignedUrl( int $expires = 0, array $query = array(), bool $internal = false ): string;

	/**
	 * 删除单个远端对象：签名并发送 DELETE 请求。
	 *
	 * @param int $timeout 超时秒数
	 * @return array{status: int, body: string, headers: array<int, string>} HTTP 响应
	 * @throws \Exception 传输失败时由 HttpClient 抛出
	 */
	public function deleteFile( int $timeout = 30 ): array {
		return HttpClient::request( 'DELETE', $this->fileUri, array(
			'headers' => $this->generateHeaders( 'DELETE' ),
			'timeout' => $timeout,
		) );
	}

	/**
	 * 批量删除远端对象：按 XML 清单发送多删请求，以响应的 Deleted 节点计数。
	 *
	 * @param array<int, string> $files   对象键列表，不含前导 /
	 * @param int                $timeout 超时秒数
	 * @return int 成功删除的对象数
	 * @throws InvalidArgumentException 远端返回非 XML 或缺少 Deleted 节点
	 */
	public function deleteBatch( array $files, int $timeout = 30 ): int {
		$this->setObjectPath( '/' );

		$body = '<?xml version="1.0" encoding="UTF-8"?><Delete><Quiet>false</Quiet>';
		foreach ( $files as $file ) {
			$body .= '<Object><Key>' . htmlspecialchars( $file, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</Key></Object>';
		}
		$body .= '</Delete>';

		$headers = $this->generateHeaders(
			'POST',
			array(
				'Content-Length' => (string) strlen( $body ),
				'Content-Type'   => 'application/xml',
				'Content-MD5'    => md5( $body ),
			),
			array( 'delete' => '' )
		);

		$response = HttpClient::request( 'POST', $this->endpoint . '/?delete', array(
			'headers' => $headers,
			'body'    => $body,
			'timeout' => $timeout,
		) );

		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $response['body'] );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( $xml === false || ! isset( $xml->Deleted ) ) {
			throw new RuntimeException( 'Batch delete failed' );
		}

		return count( $xml->Deleted );
	}

	/**
	 * 校验节点 URL 是否合法，避免空节点签出不可用的链接。
	 *
	 * @param string $endpoint 节点 URL
	 * @return string 节点 host
	 */
	protected function requireHost( string $endpoint ): string {
		$host = parse_url( $endpoint, PHP_URL_HOST );
		if ( ! is_string( $host ) || $host === '' ) {
			throw new InvalidArgumentException( 'Invalid OSS endpoint' );
		}

		return $host;
	}
}
