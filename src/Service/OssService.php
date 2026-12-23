<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\WndAttachments;
use App\Http\HttpClient;
use App\Option\SiteOptions;
use App\Oss\ObjectStorage;
use App\Oss\ObjectStorageFactory;
use InvalidArgumentException;
use Throwable;

/**
 * 对象存储驱动：只产出浏览器直传所需的 URL 与 headers，不代传文件、不决定归属。
 *
 * 对齐插件 Wnd_OSS_Handler：实例持有配置、业务方法用具名参数；签名是 OSS 特有动作，
 * 由上传 action 直接调用，不设钩子。与插件的差异：插件每请求重新构造 handler，本项目
 * 不设单例，每次调用新建实例、构造时经 SiteOptions 读当前站点配置到只读属性，
 * worker 多域名因此天然隔离。
 * hook 注册表启动期锁定，回调入口用 static 薄壳在触发时新建实例，不绑定跨请求实例。
 */
final class OssService {
	/** @var bool 是否开启对象存储 */
	private readonly bool $ossEnabled;

	/** @var string 服务商标识，Aliyun / Qcloud */
	private readonly string $ossProvider;

	/** @var string 常规节点完整 URL */
	private readonly string $ossEndpoint;

	/** @var string 常规节点外网访问 URL */
	private readonly string $ossBaseUrl;

	/** @var string 节点内子目录 */
	private readonly string $ossDirectory;

	/** @var string 私有节点完整 URL */
	private readonly string $ossPrivateEndpoint;

	/** @var int 私有链接有效期（秒） */
	private readonly int $privateLinkExpirationSeconds;

	/** @var array<int, string> 允许浏览器直传的 bucket 名（小写） */
	private readonly array $ossDirectUploadBuckets;

	/** @var array<string, string> 服务商到 AccessKey ID 的映射 */
	private readonly array $secretIds;

	/** @var array<string, string> 服务商到 AccessKey Secret 的映射 */
	private readonly array $secretKeys;

	/**
	 * 构造时统一从 SiteOptions 读取当前站点配置到只读属性；实例不跨请求共享。
	 */
	public function __construct() {
		$this->ossEnabled                   = SiteOptions::isOssEnabled();
		$this->ossProvider                  = SiteOptions::getOssProvider();
		$this->ossEndpoint                  = SiteOptions::getOssEndpoint();
		$this->ossBaseUrl                   = SiteOptions::getOssBaseUrl();
		$this->ossDirectory                 = SiteOptions::getOssDirectory();
		$this->ossPrivateEndpoint           = SiteOptions::getOssPrivateEndpoint();
		$this->privateLinkExpirationSeconds = SiteOptions::getPrivateLinkExpires();
		$this->ossDirectUploadBuckets       = SiteOptions::getDirectUploadBuckets();
		$this->secretIds                    = array(
			'Aliyun' => SiteOptions::getSecretIdFor( 'Aliyun' ),
			'Qcloud' => SiteOptions::getSecretIdFor( 'Qcloud' ),
		);
		$this->secretKeys                   = array(
			'Aliyun' => SiteOptions::getSecretKeyFor( 'Aliyun' ),
			'Qcloud' => SiteOptions::getSecretKeyFor( 'Qcloud' ),
		);
	}

	/**
	 * 装配入口：注册 URL 改写与远端删除两条钩子，启动期调用。
	 *
	 * @return void 无返回值
	 */
	public static function registerHooks(): void {
		add_filter( 'wkr_attachment_url', array( static::class, 'rewriteUrl' ), 10, 2 );
		add_action( 'wkr_before_attachment_delete', array( static::class, 'deleteFile' ), 10, 1 );
	}

	/**
	 * URL 钩子入口：新建实例后转给具名业务方法。
	 *
	 * @param string               $url        门面拼出的默认 URL（相对路径）
	 * @param array<string, mixed> $attachment 附件记录
	 * @return string 可访问 URL
	 */
	public static function rewriteUrl( string $url, array $attachment ): string {
		return ( new self() )->resolveUrl( $url, $attachment );
	}

	/**
	 * 删除钩子入口：Row 的删除钩子只传 where，按 ID 查回完整行后转给具名业务方法。
	 *
	 * @param array<string, mixed> $where 删除条件，含 ID
	 * @return void 无返回值
	 */
	public static function deleteFile( array $where ): void {
		$attachment = ( new WndAttachments() )->get( (int) ( $where['ID'] ?? 0 ) );
		if ( $attachment === null ) {
			return;
		}
		( new self() )->deleteObject( $attachment );
	}

	/**
	 * 签出上传票据：由上传动作直接调用，签名是 OSS 特有动作，不设钩子。
	 *
	 * @param string $relativePath 相对上传目录的文件路径
	 * @param string $mimeType     文件 MIME 类型
	 * @param string $md5          32 位十六进制摘要，可为空
	 * @param bool   $isPrivate    是否使用私有节点
	 * @return array<string, mixed> method / upload_url / url / headers / signed_url / object_path
	 */
	public function signTicket( string $relativePath, string $mimeType, string $md5, bool $isPrivate ): array {
		$this->assertEnabled();

		$storage = $this->createStorage( $isPrivate );
		$put     = $this->signPut( $storage, $relativePath, $mimeType, $md5 );

		return array(
			'method'      => 'PUT',
			'upload_url'  => $put['url'],
			'url'         => $this->buildPublicUrl( $relativePath ),
			'signed_url'  => $isPrivate ? $storage->buildSignedUrl( $this->privateLinkExpirationSeconds ) : '',
			'headers'     => $put['headers'],
			'object_path' => $put['object_path'],
		);
	}

	/**
	 * 按附件记录解析 URL：公开节点拼 base_url，私有节点签临时链接。
	 *
	 * @param string               $url        门面默认 URL
	 * @param array<string, mixed> $attachment 附件记录，取 file_path / meta_key
	 * @return string 可访问 URL
	 */
	public function resolveUrl( string $url, array $attachment ): string {
		$filePath = (string) $attachment['file_path'];
		if ( ! $this->ossEnabled || $filePath === '' ) {
			return $url;
		}

		$isPrivate = (string) $attachment['meta_key'] === 'file';
		if ( ! $isPrivate || $this->ossPrivateEndpoint === '' ) {
			return $this->buildPublicUrl( $filePath );
		}

		$storage = $this->createStorage( true );
		$storage->setObjectPath( $this->prependDir( $filePath ) );

		return $storage->buildSignedUrl( $this->privateLinkExpirationSeconds );
	}

	/**
	 * 按附件记录删除远端对象：失败或节点未配置时静默，不阻断附件记录删除。
	 *
	 * @param array<string, mixed> $attachment 附件记录，取 file_path / meta_key
	 * @return void 无返回值
	 */
	public function deleteObject( array $attachment ): void {
		$filePath = (string) $attachment['file_path'];
		if ( ! $this->ossEnabled || $filePath === '' ) {
			return;
		}

		$isPrivate = (string) $attachment['meta_key'] === 'file';
		try {
			$storage = $this->createStorage( $isPrivate );
			$storage->setObjectPath( $this->prependDir( $filePath ) );

			HttpClient::request( 'DELETE', $storage->getFileUri(), array( 'headers' => $storage->generateHeaders( 'DELETE' ) ) );
		} catch ( Throwable $e ) {
			// 节点缺失或远端删除失败都不阻断附件记录删除
		}
	}

	/**
	 * 临时节点的 PUT 直传签名：不写附件记录，节点准入由 action 校验。
	 *
	 * @param string               $provider     对象存储服务商
	 * @param string               $endpoint     临时节点地址
	 * @param string               $relativePath 带小时的临时对象路径
	 * @param string               $mimeType     文件 MIME 类型
	 * @param string               $md5          32 位十六进制摘要，可为空
	 * @param array<string, mixed> $query        对象存储请求参数
	 * @return array<string, mixed> 直传 URL 与 headers
	 */
	public function signDirectPut( string $provider, string $endpoint, string $relativePath, string $mimeType, string $md5, array $query ): array {
		$storage = $this->createDirectStorage( $provider, $endpoint );
		$put     = $this->signPut( $storage, $relativePath, $mimeType, $md5 );

		return array(
			'put_url'         => $put['url'],
			'url'             => $put['url'],
			'signed_url'      => $storage->buildSignedUrl( 1800, $query ),
			'internal'        => $provider === 'Aliyun' ? str_replace( '.aliyuncs.com', '-internal.aliyuncs.com', $put['url'] ) : $put['url'],
			'signed_internal' => $provider === 'Aliyun' ? $storage->buildSignedUrl( 1800, $query, true ) : $storage->buildSignedUrl( 1800, $query ),
			'headers'         => $put['headers'],
			'object_path'     => $put['object_path'],
		);
	}

	/**
	 * 临时节点的 DELETE 签名：节点准入由 action 校验。
	 *
	 * @param string $provider   对象存储服务商
	 * @param string $endpoint   临时节点地址
	 * @param string $objectPath 待删除的对象路径
	 * @return array<string, mixed> 删除 URL 与 headers
	 */
	public function signDirectDelete( string $provider, string $endpoint, string $objectPath ): array {
		$storage = $this->createDirectStorage( $provider, $endpoint );
		$storage->setObjectPath( $objectPath );

		return array(
			'delete_url' => $storage->getFileUri(),
			'headers'    => $storage->generateHeaders( 'DELETE' ),
		);
	}

	/**
	 * 批量删除临时节点文件：对齐插件 Wnd_Delete_Files_OSS 的 deleteBatch。
	 *
	 * 节点准入由 action 校验；按对象存储的多删接口 POST XML 清单，
	 * 以返回 XML 中的 Deleted 节点数作为成功删除数。
	 *
	 * @param string             $provider  对象存储服务商
	 * @param string             $endpoint  临时节点地址
	 * @param array<int, string> $filePaths 已解析的对象键（不含前导斜杠）
	 * @return int 成功删除的对象数
	 * @throws InvalidArgumentException 未开启 OSS 或远端返回失败
	 */
	public function deleteDirectFiles( string $provider, string $endpoint, array $filePaths ): int {
		$storage = $this->createDirectStorage( $provider, $endpoint );
		if ( $filePaths === array() ) {
			return 0;
		}

		$body = '<?xml version="1.0" encoding="UTF-8"?><Delete><Quiet>false</Quiet>';
		foreach ( $filePaths as $path ) {
			$body .= '<Object><Key>' . htmlspecialchars( $path, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</Key></Object>';
		}
		$body .= '</Delete>';

		$storage->setObjectPath( '/' );
		$headers = $storage->generateHeaders(
			'POST',
			array(
				'Content-Length' => (string) strlen( $body ),
				'Content-Type'   => 'application/xml',
				'Content-MD5'    => md5( $body ),
			),
			array( 'delete' => '' )
		);

		$response = HttpClient::request( 'POST', $endpoint . '/?delete', array(
			'headers' => $headers,
			'body'    => $body,
			'timeout' => 30,
		) );

		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $response['body'] );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( $xml === false || ! isset( $xml->Deleted ) ) {
			throw new InvalidArgumentException( 'Batch delete failed' );
		}

		return count( $xml->Deleted );
	}

	/**
	 * 判断节点是否为允许浏览器直传的临时节点：对齐插件 Wnd_OSS_Handler::is_direct_endpoint()。
	 *
	 * 只提供判断能力，由 action 在控制流程里调用；Service 自身不做节点准入。
	 *
	 * @param string $endpoint 节点地址
	 * @return bool bucket 在 oss_direct_bucket 白名单内时为 true
	 */
	public function isDirectEndpoint( string $endpoint ): bool {
		$host   = parse_url( $endpoint, PHP_URL_HOST );
		$bucket = is_string( $host ) ? explode( '.', $host )[0] : '';

		return $bucket !== '' && in_array( strtolower( $bucket ), $this->ossDirectUploadBuckets, true );
	}

	/**
	 * 创建临时节点签名实例：只校验 OSS 总开关，节点准入由 action 判断。
	 *
	 * @param string $provider 对象存储服务商
	 * @param string $endpoint 临时节点地址
	 * @return ObjectStorage 签名实例
	 */
	private function createDirectStorage( string $provider, string $endpoint ): ObjectStorage {
		$this->assertEnabled();

		return ObjectStorageFactory::create( $provider, $endpoint, $this->secretIds[ $provider ] ?? '', $this->secretKeys[ $provider ] ?? '' );
	}

	/**
	 * 签出 PUT 直传的 URL、headers 与对象路径：附件签名与临时节点共用这一段编排。
	 *
	 * @param ObjectStorage $storage      已选定节点的对象存储实例
	 * @param string        $relativePath 相对上传目录的文件路径
	 * @param string        $mimeType     文件 MIME 类型
	 * @param string        $md5          32 位十六进制摘要，可为空
	 * @return array<string, string|array<string, string>> url / headers / object_path
	 */
	private function signPut( ObjectStorage $storage, string $relativePath, string $mimeType, string $md5 ): array {
		$objectPath = $this->prependDir( $relativePath );
		$storage->setObjectPath( $objectPath );

		return array(
			'url'         => $storage->getFileUri(),
			'headers'     => $this->buildPutHeaders( $storage, $mimeType, $md5 ),
			'object_path' => $objectPath,
		);
	}

	/**
	 * 生成 PUT 签名头：空 md5 不进签名，浏览器也就不发送该头。
	 *
	 * @param ObjectStorage $storage  对象存储实例
	 * @param string        $mimeType 文件 MIME 类型
	 * @param string        $md5      32 位十六进制摘要，可为空
	 * @return array<string, string> 签名后的请求头
	 */
	private function buildPutHeaders( ObjectStorage $storage, string $mimeType, string $md5 ): array {
		$headers = array( 'Content-Type' => $mimeType );
		if ( $md5 !== '' ) {
			$headers['Content-MD5'] = $md5;
		}

		return $storage->generateHeaders( 'PUT', $headers );
	}

	/**
	 * 按配置拼接对象路径：目录来自 option 的 oss_dir。
	 *
	 * @param string $relativePath 相对上传目录的文件路径
	 * @return string OSS 对象路径
	 */
	private function prependDir( string $relativePath ): string {
		$dir = $this->ossDirectory;

		return $dir === '' ? $relativePath : $dir . '/' . $relativePath;
	}

	/**
	 * 公开访问 URL：base_url 通常已包含 dir 段，因此只拼相对文件路径。
	 *
	 * @param string $relativePath 相对上传目录的文件路径
	 * @return string 文件访问 URL
	 */
	private function buildPublicUrl( string $relativePath ): string {
		return $this->ossBaseUrl . '/' . ltrim( $relativePath, '/' );
	}

	/**
	 * 按是否私有存储选择节点并创建签名实例。
	 *
	 * @param bool $isPrivate 是否使用私有节点
	 * @return ObjectStorage 签名实例
	 */
	private function createStorage( bool $isPrivate ): ObjectStorage {
		$provider = $this->ossProvider;
		$endpoint = $this->ossEndpoint;
		if ( $isPrivate ) {
			if ( $this->ossPrivateEndpoint === '' ) {
				throw new InvalidArgumentException( 'Private OSS endpoint is not configured' );
			}
			$endpoint = $this->ossPrivateEndpoint;
		}

		return ObjectStorageFactory::create( $provider, $endpoint, $this->secretIds[ $provider ] ?? '', $this->secretKeys[ $provider ] ?? '' );
	}

	/**
	 * 未开启对象存储时拒绝签名，避免空节点签出无效链接。
	 *
	 * @return void 无返回值
	 */
	private function assertEnabled(): void {
		if ( ! $this->ossEnabled ) {
			throw new InvalidArgumentException( 'Object storage is disabled' );
		}
	}
}
