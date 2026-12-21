<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Api\Action\User\ActionApiUserAdmin;
use App\Http\HttpException;
use App\Http\Request;
use App\Service\ServiceException;
use App\Service\UserService;

/**
 * POST /api/action/admin/update-user-status
 *
 * 封禁 / 解封用户：请求体 { user: { ID, status } }，status 取 banned / ok。
 * 权限由管理员动作基类裁决，业务规则由 UserService 裁决，execute 只转交并转换错误码。
 */
final class UpdateUserStatus extends ActionApiUserAdmin {
	/** @var int 目标用户 ID */
	private int $id = 0;

	/** @var string 目标状态 */
	private string $status = '';

	/**
	 * 解析并校验用户 ID 与状态，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段非法抛 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$fields = $this->getUserFields( $request );
		$id     = $this->getUserId( $fields );
		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'user' => 'user.ID is required' ) );
		}

		$status = $this->getTextField( $fields, 'status' );
		if ( $status !== 'banned' && $status !== 'ok' ) {
			throw HttpException::validationError( array( 'status' => 'status must be banned or ok' ) );
		}

		$this->id     = $id;
		$this->status = $status;
	}

	/**
	 * 更新用户状态。
	 * @return array<string, mixed> 用户 ID 与状态
	 */
	#[\Override]
	protected function execute(): array {
		try {
			( new UserService() )->updateStatus( $this->id, $this->status );
		} catch ( ServiceException $e ) {
			throw HttpException::badRequest( $e->errorCode, $e->getMessage() );
		}

		return array( 'ID' => $this->id, 'status' => $this->status );
	}
}
