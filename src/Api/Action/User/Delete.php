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
final class Delete extends UserAdminActionApi {
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$id = $this->getUserId( $this->getUserFields( $request ) );
		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'user' => 'user.ID is required' ) );
		}

		return array( 'ID' => $id );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		$id = (int) $input['ID'];
		try {
			( new UserService() )->delete( $id );
		} catch ( ServiceException $e ) {
			throw HttpException::badRequest( $e->errorCode, $e->getMessage() );
		}

		return array( 'ID' => $id );
	}
}
