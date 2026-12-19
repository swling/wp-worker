<?php
declare( strict_types=1 );

namespace App\Api\Action\Oss;

use App\Api\ActionApi;
use App\Http\HttpException;
use App\Http\Request;
use App\Service\OssService;
use InvalidArgumentException;

/**
 * POST /api/action/oss/sign-direct
 *
 * 临时节点的浏览器直传签名：不写附件记录。节点 bucket 必须列入 option 'wnd'
 * 的 oss_direct_bucket，避免与站内常规存储节点共用签名权限，该准入判断在 checkAccess() 完成。
 * 对齐插件 Wnd_Sign_OSS_Direct：PUT 上传与 DELETE 删除各自解析、各自签名，字段落在带类型属性上。
 */
final class SignDirect extends ActionApi {
	/** 签名接口按 IP 限流，避免被当作开放的签名放大器。 */
	protected int $rateLimitMax    = 20;
	protected int $rateLimitWindow = 60;

	/** @var string 请求方法，PUT 上传或 DELETE 删除 */
	private string $method = 'PUT';

	/** @var string 对象存储服务商 */
	private string $provider = '';

	/** @var string 临时节点地址 */
	private string $endpoint = '';

	/** @var array<string, string> 对象存储请求参数（裁剪变换等） */
	private array $query = array();

	// PUT 专用字段
	/** @var string 小写扩展名 */
	private string $extension = '';

	/** @var string 文件 MIME 类型 */
	private string $mimeType = '';

	/** @var string 32 位十六进制摘要，可为空 */
	private string $md5 = '';

	// DELETE 专用字段
	/** @var string 从文件 URL 解析出的对象路径 */
	private string $objectPath = '';

	/**
	 * 节点准入：bucket 必须列入临时节点白名单。校验在参数解析之前，直接从请求读取。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，非白名单节点中断
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		$endpoint = (string) $request->body( 'endpoint', '' );
		if ( $endpoint !== '' && ! ( new OssService() )->isDirectEndpoint( $endpoint ) ) {
			throw HttpException::badRequest( 'oss_endpoint_not_allowed', 'This endpoint is not allowed' );
		}
	}

	/**
	 * 解析公共字段，再按方法分派到 PUT / DELETE 各自的解析。
	 *
	 * 字段落在属性上，返回空数组仅为满足基类契约，execute() 不读该返回值。
	 *
	 * @param Request $request 当前请求
	 * @return array<string, mixed> 空数组
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$this->method = strtoupper( (string) $request->body( 'method', 'PUT' ) );
		if ( ! in_array( $this->method, array( 'PUT', 'DELETE' ), true ) ) {
			throw HttpException::validationError( array( 'method' => 'Unsupported method' ) );
		}

		$this->provider = (string) ( $request->body( 'provider', '' ) ?? $request->body( 'oss_sp', '' ) );
		$this->endpoint = (string) $request->body( 'endpoint', '' );
		if ( $this->provider === '' || filter_var( $this->endpoint, FILTER_VALIDATE_URL ) === false ) {
			throw HttpException::validationError( array( 'endpoint' => 'provider and endpoint are required' ) );
		}

		$body  = $request->getBodyData();
		$query = isset( $body['query'] ) && is_array( $body['query'] ) ? $body['query'] : array();
		foreach ( $query as $key => $value ) {
			// 签名底层会 urlencode 每个值，数组/对象等非标量会直接 500，这里提前转成 422。
			if ( ! is_scalar( $value ) && $value !== null ) {
				throw HttpException::validationError( array( 'query' => 'query values must be scalar' ) );
			}
			$this->query[ (string) $key ] = (string) $value;
		}

		if ( $this->method === 'DELETE' ) {
			$this->parseDeleteData( $request );
		} else {
			$this->parsePutData( $request );
		}

		return array();
	}

	/**
	 * 解析 DELETE 签名所需的文件 URL。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，非法 URL 抛 422
	 */
	private function parseDeleteData( Request $request ): void {
		$file = (string) $request->body( 'file', '' );
		$path = parse_url( $file, PHP_URL_PATH );
		if ( ! is_string( $path ) || $path === '' || str_contains( $path, '..' ) ) {
			throw HttpException::validationError( array( 'file' => 'Invalid file URL' ) );
		}

		$this->objectPath = $path;
	}

	/**
	 * 解析 PUT 签名所需的文件信息：扩展名、MIME、摘要。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，非法字段抛 422
	 */
	private function parsePutData( Request $request ): void {
		$this->extension = strtolower( (string) $request->body( 'extension', '' ) );
		$this->mimeType  = (string) $request->body( 'mime_type', '' );
		if ( preg_match( '/^[a-z0-9]{1,10}$/', $this->extension ) !== 1 || $this->mimeType === '' ) {
			throw HttpException::validationError( array( 'extension' => 'Invalid file extension or MIME type' ) );
		}

		$this->md5 = (string) $request->body( 'md5', '' );
		if ( $this->md5 !== '' && preg_match( '/^[0-9a-f]{32}$/i', $this->md5 ) !== 1 ) {
			throw HttpException::validationError( array( 'md5' => 'Invalid file md5' ) );
		}
	}

	/**
	 * 按方法分派到 PUT / DELETE 签名；配置限制与服务商错误转成 400。
	 *
	 * @param array<string, mixed> $input 基类契约占位，字段已解析到类属性
	 * @return array<string, mixed> 直传或删除所需的 URL 与 headers
	 */
	#[\Override]
	protected function execute( array $input ): array {
		unset( $input );

		try {
			return $this->method === 'DELETE' ? $this->signDelete() : $this->signPut();
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'oss_sign_failed', $e->getMessage() );
		}
	}

	/**
	 * 生成临时节点 PUT 签名，路径在动作层按小时生成并带用户标识，不参与附件。
	 *
	 * @return array<string, mixed> 直传 URL 与 headers
	 */
	private function signPut(): array {
		$userId       = $this->currentUser?->id ?? 0;
		$relativePath = gmdate( 'Y/m/d/H/' ) . uniqid( 'oss-' ) . '_' . $userId . '.' . $this->extension;

		return ( new OssService() )->signDirectPut( $this->provider, $this->endpoint, $relativePath, $this->mimeType, $this->md5, $this->query );
	}

	/**
	 * 生成临时节点 DELETE 签名。
	 *
	 * @return array<string, mixed> 删除 URL 与 headers
	 */
	private function signDelete(): array {
		return ( new OssService() )->signDirectDelete( $this->provider, $this->endpoint, $this->objectPath );
	}
}
