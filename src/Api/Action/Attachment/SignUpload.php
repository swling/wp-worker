<?php
declare( strict_types=1 );

namespace App\Api\Action\Attachment;

use App\Api\ActionApiUser;
use App\DB\Table\Posts;
use App\Http\HttpException;
use App\Http\Request;
use App\Permission\PostPermissionController;
use App\Service\AttachmentService;
use App\Service\OssService;
use InvalidArgumentException;

/**
 * POST /api/action/attachment/sign-upload
 *
 * 附件上传的统一入口：登录后取存储票据，再创建附件记录与归属。浏览器按票据直传，本接口不接收文件二进制。
 * 字段在 validate() 解析为带类型属性，execute() 直接消费属性；签名由存储驱动具名方法产出。
 */
final class SignUpload extends ActionApiUser {
	/** @var string 小写扩展名 */
	private string $extension = '';

	/** @var string 文件 MIME 类型 */
	private string $mimeType = '';

	/** @var string 32 位十六进制摘要，可为空 */
	private string $md5 = '';

	/** @var string 归属 meta 键名 */
	private string $metaKey = '';

	/** @var int 归属文章 ID，0 表示归属用户 */
	private int $postParent = 0;

	/** @var bool 是否使用私有存储节点 */
	private bool $isPrivate = false;

	/**
	 * 归属文章时先校验对象级编辑权限；匿名由用户动作基类先行拦截。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，越权或文章不存在时抛异常
	 */
	#[\Override]
	protected function checkUserAccess( Request $request ): void {
		parent::checkUserAccess( $request );

		$raw = $request->body( 'post_parent', '0' );
		if ( $raw === null || ! ctype_digit( $raw ) || (int) $raw === 0 ) {
			return;
		}

		$post = ( new Posts() )->get( (int) $raw );
		if ( $post === null ) {
			throw HttpException::badRequest( 'post_not_found', 'Post not found' );
		}

		PostPermissionController::getInstance( (string) $post['post_type'] )->checkEdit( $post );
	}

	/**
	 * 解析并校验文件字段，写入类属性。
	 *
	 * 字段落在属性上，返回空数组仅为满足基类契约，execute() 不读该返回值。
	 *
	 * @param Request $request 当前请求
	 * @return array<string, mixed> 空数组
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$this->extension = strtolower( (string) $request->body( 'extension', '' ) );
		if ( preg_match( '/^[a-z0-9]{1,10}$/', $this->extension ) !== 1 ) {
			throw HttpException::validationError( array( 'extension' => 'Invalid file extension' ) );
		}

		$this->mimeType = (string) $request->body( 'mime_type', '' );
		if ( preg_match( '#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $this->mimeType ) !== 1 ) {
			throw HttpException::validationError( array( 'mime_type' => 'Invalid MIME type' ) );
		}

		$md5 = (string) $request->body( 'md5', '' );
		if ( $md5 !== '' && preg_match( '/^[0-9a-f]{32}$/i', $md5 ) !== 1 ) {
			throw HttpException::validationError( array( 'md5' => 'Invalid file md5' ) );
		}
		$this->md5 = $md5;

		// meta_key 允许为空：归属文章时正文图片不写 meta，防孤立校验在门面按归属规则判定。
		$this->metaKey = (string) $request->body( 'meta_key', '' );

		$postParent       = (string) $request->body( 'post_parent', '0' );
		$this->postParent = ctype_digit( $postParent ) ? (int) $postParent : 0;
		$this->isPrivate  = in_array( $request->body( 'is_private', '' ), array( '1', 'true', 'yes' ), true );

		return array();
	}

	/**
	 * 取签名票据、创建附件记录；无可用驱动或服务层预期错误转成 400。
	 *
	 * @param array<string, mixed> $input 基类契约占位，字段已解析到类属性
	 * @return array<string, mixed> 上传票据与附件 ID
	 */
	#[\Override]
	protected function execute( array $input ): array {
		unset( $input );

		$attachments = new AttachmentService();
		$filePath    = $attachments->generateFilePath( $this->extension, $this->currentUser->id );

		try {
			$ticket = ( new OssService() )->signTicket( $filePath, $this->mimeType, $this->md5, $this->isPrivate );

			$attachmentId = $attachments->createAttachment( $filePath, $this->mimeType, $this->metaKey, $this->postParent, $this->currentUser->id );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'attachment_sign_failed', $e->getMessage() );
		}

		$ticket['id']        = $attachmentId;
		$ticket['file_path'] = $filePath;

		return $ticket;
	}
}
