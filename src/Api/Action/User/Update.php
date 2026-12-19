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
final class Update extends ActionApiUserAdmin {
	/** @var array<int, string> 可更新的用户列，登录名不在其中 */
	private const WRITABLE_FIELDS = array( 'user_url', 'display_name', 'user_nicename', 'user_status', 'password', 'meta' );

	/** @var int 目标用户 ID */
	private int $id = 0;

	/** @var array<string, mixed> 待更新字段，交 UserService */
	private array $data = array();

	/**
	 * 解析并校验用户字段，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段不合法抛 400 / 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$fields = $this->getUserFields( $request );
		$id     = $this->getUserId( $fields );
		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'user' => 'user.ID is required' ) );
		}

		$this->id = $id;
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

		$this->data = $data;
	}

	/**
	 * 更新用户。
	 * @return array<string, mixed> 用户 ID
	 */
	#[\Override]
	protected function execute(): array {
		try {
			( new UserService() )->update( $this->id, $this->data );
		} catch ( ServiceException $e ) {
			throw HttpException::badRequest( $e->errorCode, $e->getMessage() );
		}

		return array( 'ID' => $this->id );
	}
}
