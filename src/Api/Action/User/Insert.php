<?php
declare( strict_types=1 );

namespace App\Api\Action\User;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\ServiceException;
use App\Service\UserService;

/**
 * POST /api/action/user/insert
 *
 * 新建用户：请求体 { user: { user_login, user_email, display_name, password, role, meta } }。
 * 权限由管理员动作基类裁决；validate 校验必填、邮箱格式与角色声明，
 * 登录名与邮箱唯一性由 UserService 写入时裁决，execute 只转交并转换错误码。
 */
final class Insert extends UserAdminActionApi {
	/** @var array<int, string> 可选核心列与凭据字段，登录名与角色单独处理 */
	private const WRITABLE_FIELDS = array( 'user_email', 'user_url', 'display_name', 'user_nicename', 'user_status', 'password', 'meta' );

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$fields = $this->getUserFields( $request );
		$login  = $this->getTextField( $fields, 'user_login' );
		if ( $login === '' ) {
			throw HttpException::validationError( array( 'user_login' => 'user_login is required' ) );
		}

		$data  = array( 'user_login' => $login, 'role' => $this->getRoleField( $fields, 'author' ) );
		$email = $this->getEmailField( $fields );
		if ( $email !== '' ) {
			$data['user_email'] = $email;
		}
		foreach ( static::WRITABLE_FIELDS as $field ) {
			if ( $field !== 'user_email' && array_key_exists( $field, $fields ) ) {
				$data[ $field ] = $fields[ $field ];
			}
		}

		return array( 'data' => $data );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		try {
			$id = ( new UserService() )->create( (array) $input['data'] );
		} catch ( ServiceException $e ) {
			throw HttpException::badRequest( $e->errorCode, $e->getMessage() );
		}

		return array( 'ID' => $id );
	}
}
