<?php
declare( strict_types=1 );

namespace App\Api\Action\Attachment;

use App\Api\ActionApiUser;
use App\DB\Table\WndAttachments;
use App\Http\HttpException;
use App\Http\Request;
use App\Service\AttachmentService;
use InvalidArgumentException;

use function current_user_can;

/**
 * POST /api/action/attachment/delete
 *
 * 删除单个附件：对齐插件 Wnd_Delete_File。先按附件 ID 读记录做对象级权限裁决，
 * 再经门面删记录（门面触发 wkr_before_delete_attachment 删除远端文件并清归属 meta）。
 * 字段在 validate() 解析为带类型属性，execute() 直接消费属性。
 */
final class Delete extends ActionApiUser {
	/** @var int 待删除的附件记录 ID */
	private int $fileId = 0;

	/**
	 * 对象级权限：附件必须存在；管理员可删任意，其他用户只能删自己的附件。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，越权或附件不存在时抛异常
	 */
	#[\Override]
	protected function checkUserAccess( Request $request ): void {
		parent::checkUserAccess( $request );

		$raw = $request->body( 'file_id', '0' );
		if ( $raw === null || ! ctype_digit( $raw ) || (int) $raw <= 0 ) {
			return;
		}

		$attachment = ( new WndAttachments() )->get( (int) $raw );
		if ( $attachment === null ) {
			throw HttpException::badRequest( 'attachment_not_found', 'Attachment not found' );
		}

		if ( current_user_can( 'manage_others' ) ) {
			return;
		}

		if ( (int) $attachment['user_id'] !== $this->currentUser->id ) {
			throw HttpException::forbidden( 'attachment_delete_denied', 'Not allowed to delete this attachment' );
		}
	}

	/**
	 * 解析附件 ID，写入类属性。
	 *
	 * @param Request $request 当前请求
	 * @return array<string, mixed> 空数组，字段已解析到类属性
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$raw = (string) $request->body( 'file_id', '0' );
		if ( ! ctype_digit( $raw ) || (int) $raw <= 0 ) {
			throw HttpException::validationError( array( 'file_id' => 'file_id is required' ) );
		}
		$this->fileId = (int) $raw;

		return array();
	}

	/**
	 * 经门面删除附件：门面负责触发远端删除与清理归属 meta。
	 *
	 * @param array<string, mixed> $input 基类契约占位，字段已解析到类属性
	 * @return array<string, mixed> 已删除的附件 ID
	 */
	#[\Override]
	protected function execute( array $input ): array {
		unset( $input );

		try {
			( new AttachmentService() )->deleteAttachment( $this->fileId );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'attachment_delete_failed', $e->getMessage() );
		}

		return array( 'ID' => $this->fileId );
	}
}
