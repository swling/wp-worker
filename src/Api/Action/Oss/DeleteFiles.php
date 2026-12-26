<?php
declare( strict_types=1 );

namespace App\Api\Action\Oss;

use App\Api\ActionApi;
use App\Getway\OssGetway;
use App\Http\HttpException;
use App\Http\Request;
use App\Service\OssService;
use InvalidArgumentException;

/**
 * POST /api/action/oss/delete-files
 *
 * 批量删除临时节点的浏览器直传文件：对齐插件 Wnd_Delete_Files_OSS，文件不写附件记录，
 * 只按 URL 解析出的对象键删除。节点必须列入插件配置的 oss_direct_bucket 白名单，
 * 该准入判断在 checkAccess() 完成。字段在 parseData() 解析为带类型属性，execute() 直接消费属性。
 */
final class DeleteFiles extends ActionApi {
	/** 签名接口按 IP 限流，避免被当作开放的批量删除放大器。 */
	protected int $rateLimitMax    = 20;
	protected int $rateLimitWindow = 60;

	/** @var string 对象存储服务商 */
	private string $provider = '';

	/** @var string 临时节点地址 */
	private string $endpoint = '';

	/** @var array<int, string> 从文件 URL 解析出的对象键 */
	private array $objectKeys = array();

	/**
	 * 节点准入：bucket 必须列入临时节点白名单。校验在参数解析之前，直接从请求读取。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，非白名单节点中断
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		$endpoint = (string) $request->getBody( 'endpoint', '' );
		if ( $endpoint !== '' && ! ( new OssService() )->isDirectEndpoint( $endpoint ) ) {
			throw HttpException::badRequest( 'oss_endpoint_not_allowed', 'This endpoint is not allowed' );
		}
	}

	/**
	 * 解析服务商、节点与待删文件 URL，写入类属性。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段已解析到类属性
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$this->provider = (string) ( $request->getBody( 'provider', '' ) ?? $request->getBody( 'oss_sp', '' ) );
		$this->endpoint = (string) $request->getBody( 'endpoint', '' );
		if ( $this->provider === '' || filter_var( $this->endpoint, FILTER_VALIDATE_URL ) === false ) {
			throw HttpException::validationError( array( 'endpoint' => 'provider and endpoint are required' ) );
		}

		$body  = $request->getBodyData();
		$files = $body['files'] ?? array();
		if ( ! is_array( $files ) || $files === array() ) {
			throw HttpException::validationError( array( 'files' => 'files must be a non-empty array' ) );
		}

		foreach ( $files as $file ) {
			if ( ! is_string( $file ) ) {
				throw HttpException::validationError( array( 'files' => 'file URL must be a string' ) );
			}
			$path = parse_url( $file, PHP_URL_PATH );
			if ( ! is_string( $path ) || $path === '' || str_contains( $path, '..' ) ) {
				throw HttpException::validationError( array( 'files' => 'Invalid file URL' ) );
			}
			$this->objectKeys[] = ltrim( $path, '/' );
		}
	}

	/**
	 * 批量删除远端文件：节点白名单与服务商错误转成 400。
	 *
	 * @return array<string, mixed> 成功删除的对象数
	 */
	#[\Override]
	protected function execute(): array {
		try {
			$count = $this->deleteFiles();
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'oss_delete_failed', $e->getMessage() );
		}

		return array( 'count' => $count );
	}

	/**
	 * 委托对象存储的多删原语，返回成功删除的对象数。
	 *
	 * @return int 成功删除的对象数
	 * @throws InvalidArgumentException 节点或密钥未配置
	 * @throws RuntimeException 远端返回失败或 XML 无法解析
	 */
	private function deleteFiles(): int {
		if ( $this->objectKeys === array() ) {
			return 0;
		}

		$storage = ( new OssGetway() )->createDirectStorage( $this->provider, $this->endpoint );

		return $storage->deleteBatch( $this->objectKeys );
	}
}
