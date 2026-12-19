<?php
declare( strict_types=1 );

namespace App\Api\Action\User;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\ServiceException;
use App\Service\UserService;

/**
 * POST /api/action/user/delete
 *
 * 删除用户：请求体 { user: { ID } }。权限由管理员动作基类裁决，
 * 目标存在性由 UserService 写入时裁决，execute 只转交并转换错误码。
 */
final class Delete extends ActionApiUserAdmin {
	/** @var int 目标用户 ID */
	private int $id = 0;

	/**
	 * 解析并校验用户 ID，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，ID 非法抛 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$id = $this->getUserId( $this->getUserFields( $request ) );
		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'user' => 'user.ID is required' ) );
		}

		$this->id = $id;
	}

	/**
	 * 删除用户。
	 * @return array<string, mixed> 用户 ID
	 */
	#[\Override]
	protected function execute(): array {
		try {
			( new UserService() )->delete( $this->id );
		} catch ( ServiceException $e ) {
			throw HttpException::badRequest( $e->errorCode, $e->getMessage() );
		}

		return array( 'ID' => $this->id );
	}
}
