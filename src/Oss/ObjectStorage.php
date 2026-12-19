<?php
declare( strict_types=1 );

namespace App\Oss;

use InvalidArgumentException;

/**
 * 对象存储签名基类：只负责生成浏览器直传所需的 URL 与 headers，不代传文件。
 *
 * 从插件 Wnd\Component\CloudObjectStorage\CloudObjectStorage 移植，去掉了服务器中转
 * 上传与删除（本项目只走浏览器直传），保留对象路径与文件 URI 的统一口径：
 * - objectPath：以 / 开头的对象相对路径，由调用方传入；
 * - fileUri：endpoint + objectPath，浏览器 PUT 的目标地址。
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
