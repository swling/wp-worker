<?php
declare( strict_types=1 );

namespace App\Api\Action\User;

use App\Api\ActionApiUser;
use App\Auth\Auth;
use App\Auth\PasswordHash;
use App\DB\Table\Users;
use App\Http\HttpException;
use App\Http\Request;
use App\Service\UserService;

/**
 * POST /api/action/user/update-password
 *
 * 登录用户修改自己的密码：{ user: { current_password, password, password_confirmation } }。
 * 先校验原密码，再校验新密码长度与二次确认，最后交 UserService 写入。
 */
final class UpdatePassword extends ActionApiUser {
	/** @var int 当前用户 ID */
	private int $userId = 0;

	/** @var string 原密码 */
	private string $currentPassword = '';

	/** @var string 新密码 */
	private string $newPassword = '';

	/**
	 * 解析并校验密码字段，写入属性。
	 * @param Request $request 当前请求
	 * @return void 字段不合法抛 422，未登录抛 401
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		if ( $this->currentUser === null ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
		$this->userId = $this->currentUser->id;

		$body   = $request->getBodyData();
		$fields = isset( $body['user'] ) && is_array( $body['user'] ) ? $body['user'] : array();

		$this->currentPassword = PasswordHash::normalizePassword( $this->readPasswordField( $fields, 'current_password' ) );
		$newPassword           = PasswordHash::normalizePassword( $this->readPasswordField( $fields, 'password' ) );
		$confirmation          = PasswordHash::normalizePassword( $this->readPasswordField( $fields, 'password_confirmation' ) );

		if ( $this->currentPassword === '' ) {
			throw HttpException::validationError( array( 'current_password' => 'Current password is required' ) );
		}
		if ( strlen( $newPassword ) < 6 ) {
			throw HttpException::validationError( array( 'password' => 'Password must be at least 6 characters' ) );
		}
		if ( strlen( $newPassword ) > PasswordHash::MAX_PASSWORD_BYTES ) {
			throw HttpException::validationError( array( 'password' => 'Password is too long' ) );
		}
		if ( $newPassword !== $confirmation ) {
			throw HttpException::validationError( array( 'password_confirmation' => 'Passwords do not match' ) );
		}

		$this->newPassword = $newPassword;
	}

	/**
	 * 校验原密码并写入新密码。
	 * @return array<string, mixed> 用户 ID
	 */
	#[\Override]
	protected function execute(): array {
		$user = ( new Users() )->get( $this->userId );
		$hash = is_array( $user ) ? (string) ( $user['user_pass'] ?? '' ) : '';

		if ( $hash === '' || ! Auth::verifyPassword( $this->currentPassword, $hash ) ) {
			throw HttpException::badRequest( 'invalid_current_password', 'Current password is incorrect' );
		}

		( new UserService() )->update( $this->userId, array( 'password' => $this->newPassword ) );

		return array( 'ID' => $this->userId );
	}

	/**
	 * 读取原始密码字段：首尾空白由 PasswordHash 统一归一化，与各写入口保持同一口径。
	 * @param array<string, mixed> $fields user 分区
	 * @param string $key 字段名
	 * @return string 字段值
	 */
	private function readPasswordField( array $fields, string $key ): string {
		return isset( $fields[ $key ] ) && is_string( $fields[ $key ] ) ? $fields[ $key ] : '';
	}
}
