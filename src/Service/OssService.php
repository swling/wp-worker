<?php
declare( strict_types=1 );

namespace App\Service;

use App\Cloud\Storage\ObjectStorage;
use App\DB\Table\WndAttachments;
use App\Getway\OssGetway;
use App\SiteOptions;
use Throwable;

/**
 * 对象存储业务处理：附件链接重写、远端删除联动、上传票据与临时节点准入。
 *
 * 对齐插件 Wnd_OSS_Handler：构造时从 SiteOptions 读取当前站点配置到只读属性，
 * 注册并响应附件 URL 改写与物理文件删除两条扩展点；厂商实例创建委托 OssGetway，
 * 临时直传节点的签名与批量删除由对应 action 直接调 OssGetway 完成。
 * hook 注册表启动期锁定，回调入口用 static 薄壳在触发时新建实例，不绑定跨请求实例。
 */
final class OssService {
	/** @var OssGetway 当前请求的对象存储网关 */
	private readonly OssGetway $getway;

	/** @var string 常规节点外网访问 URL */
	private readonly string $ossBaseUrl;

	/** @var string 节点内子目录 */
	private readonly string $ossDirectory;

	/** @var int 私有链接有效期（秒） */
	private readonly int $privateLinkExpirationSeconds;

	/** @var array<int, string> 允许浏览器直传的 bucket 名（小写） */
	private readonly array $directUploadBuckets;

	/**
	 * 构造时统一从 SiteOptions 读取当前站点配置到只读属性。
	 */
	public function __construct() {
		$this->getway                      = new OssGetway();
		$this->ossBaseUrl                  = SiteOptions::getOssBaseUrl();
		$this->ossDirectory                = SiteOptions::getOssDirectory();
		$this->privateLinkExpirationSeconds = SiteOptions::getPrivateLinkExpires();
		$this->directUploadBuckets         = SiteOptions::getDirectUploadBuckets();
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
	 * 按附件记录解析 URL：公开节点拼 base_url，私有节点签临时链接。
	 *
	 * @param string               $url        门面默认 URL
	 * @param array<string, mixed> $attachment 附件记录，取 file_path / meta_key
	 * @return string 可访问 URL
	 */
	public function resolveUrl( string $url, array $attachment ): string {
		$filePath = (string) $attachment['file_path'];
		if ( ! $this->getway->isEnabled() || $filePath === '' ) {
			return $url;
		}

		$isPrivate = (string) $attachment['meta_key'] === 'file';
		if ( ! $isPrivate || ! $this->getway->hasPrivateEndpoint() ) {
			return $this->buildPublicUrl( $filePath );
		}

		return $this->buildPrivateSignedUrl( $filePath );
	}

	/**
	 * 按附件记录删除远端对象：失败或节点未配置时静默，不阻断附件记录删除。
	 *
	 * @param array<string, mixed> $attachment 附件记录，取 file_path / meta_key
	 * @return void 无返回值
	 */
	public function deleteObject( array $attachment ): void {
		$filePath = (string) $attachment['file_path'];
		if ( ! $this->getway->isEnabled() || $filePath === '' ) {
			return;
		}

		$isPrivate = (string) $attachment['meta_key'] === 'file';
		try {
			$this->deleteObjectByPath( $filePath, $isPrivate );
		} catch ( Throwable $e ) {
			// 节点缺失或远端删除失败都不阻断附件记录删除
		}
	}

	/**
	 * 签出附件上传票据：由上传动作直接调用，签名是 OSS 特有动作，不设钩子。
	 *
	 * @param string $relativePath 相对上传目录的文件路径
	 * @param string $mimeType     文件 MIME 类型
	 * @param string $md5          32 位十六进制摘要，可为空
	 * @param bool   $isPrivate    是否使用私有节点
	 * @return array<string, mixed> method / upload_url / url / headers / signed_url / object_path
	 */
	public function signTicket( string $relativePath, string $mimeType, string $md5, bool $isPrivate ): array {
		$storage = $this->getway->createStorage( $isPrivate );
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
	 * 判断节点是否为允许浏览器直传的临时节点：对齐插件 Wnd_OSS_Handler::is_direct_endpoint()。
	 *
	 * 只提供判断能力，由 action 在 checkAccess() 调用；本类不做控制流。
	 *
	 * @param string $endpoint 节点地址
	 * @return bool bucket 在 oss_direct_bucket 白名单内时为 true
	 */
	public function isDirectEndpoint( string $endpoint ): bool {
		$host   = parse_url( $endpoint, PHP_URL_HOST );
		$bucket = is_string( $host ) ? explode( '.', $host )[0] : '';

		return $bucket !== '' && in_array( strtolower( $bucket ), $this->directUploadBuckets, true );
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
	 * 私有节点的临时签名链接。
	 *
	 * @param string $relativePath 相对上传目录的文件路径
	 * @return string 私有签名链接
	 */
	private function buildPrivateSignedUrl( string $relativePath ): string {
		$storage = $this->getway->createStorage( true );
		$storage->setObjectPath( $this->prependDir( $relativePath ) );

		return $storage->buildSignedUrl( $this->privateLinkExpirationSeconds );
	}

	/**
	 * 按相对路径删除远端对象：失败由调用方决定是否静默。
	 *
	 * @param string $relativePath 相对上传目录的文件路径
	 * @param bool   $isPrivate    是否使用私有节点
	 * @return void 无返回值
	 */
	private function deleteObjectByPath( string $relativePath, bool $isPrivate ): void {
		$storage = $this->getway->createStorage( $isPrivate );
		$storage->setObjectPath( $this->prependDir( $relativePath ) );

		$storage->deleteFile();
	}

	/**
	 * 签出附件 PUT 直传的 URL、headers 与对象路径。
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
}
