<?php
declare( strict_types=1 );

namespace App\Api\Action\User;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\ServiceException;
use App\Service\UserService;

/**
 * POST /api/action/user/update
 *
 * 更新用户：请求体 { user: { ID, user_email, display_name, password, role, meta } }。
 * 权限由管理员动作基类裁决；validate 校验必填、邮箱格式与角色声明，
 * 目标存在性、邮箱与角色由 UserService 写入时裁决，execute 只转交并转换错误码。
 * 登录名不可改。
 */
final class Update extends UserAdminActionApi {
	/** @var array<int, string> 可更新的用户列，登录名不在其中 */
	private const WRITABLE_FIELDS = array( 'user_url', 'display_name', 'user_nicename', 'user_status', 'password', 'meta' );

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$fields = $this->getUserFields( $request );
		$id     = $this->getUserId( $fields );
		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'user' => 'user.ID is required' ) );
		}

		$data = array();
		if ( array_key_exists( 'user_email', $fields ) ) {
			$data['user_email'] = $this->getEmailField( $fields );
		}
		if ( array_key_exists( 'role', $fields ) ) {
			$data['role'] = $this->getRoleField( $fields, '' );
		}
		foreach ( static::WRITABLE_FIELDS as $field ) {
			if ( array_key_exists( $field, $fields ) ) {
				$data[ $field ] = $fields[ $field ];
			}
		}

		return array( 'id' => $id, 'data' => $data );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		$id = (int) $input['id'];
		try {
			( new UserService() )->update( $id, (array) $input['data'] );
		} catch ( ServiceException $e ) {
			throw HttpException::badRequest( $e->errorCode, $e->getMessage() );
		}

		return array( 'ID' => $id );
	}
}
