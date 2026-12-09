<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\UserMeta;
use App\DB\Table\Users;
use InvalidArgumentException;
use LogicException;

/**
 * 用户写入服务：用户核心列与 usermeta 一起更新。
 */
final class UserService extends AbstractService {
	/** @var array<int, string> */
	private const USER_COLUMNS = array( 'user_nicename', 'user_email', 'user_url', 'display_name', 'user_status' );

	/** @var array<int, string> */
	private const INTEGER_COLUMNS = array( 'user_status' );

	/**
	 * 新建用户及其 meta，登录名必填且唯一，密码哈希后写入。
	 *
	 * @param array<string, mixed> $data user_login 必填，password 可选明文，meta 为可选键
	 * @return int 新用户 ID
	 */
	public function create( array $data ): int {
		$login = $this->normalizeText( $data['user_login'] ?? '' );
		if ( $login === '' ) {
			throw new InvalidArgumentException( 'user_login is required' );
		}

		$users = new Users();
		if ( $users->getByLogin( $login ) !== null ) {
			throw new InvalidArgumentException( 'user_login already exists' );
		}

		$userData = array( 'user_login' => $login );
		foreach ( self::USER_COLUMNS as $column ) {
			if ( ! array_key_exists( $column, $data ) ) {
				continue;
			}
			$userData[ $column ] = in_array( $column, self::INTEGER_COLUMNS, true )
				? $this->normalizeInteger( $data[ $column ] )
				: $this->normalizeText( $data[ $column ] );
		}
		$userData['user_email'] = $this->validateEmail( $userData['user_email'] ?? '' );
		if ( ( $userData['display_name'] ?? '' ) === '' ) {
			$userData['display_name'] = $login;
		}
		if ( ( $userData['user_nicename'] ?? '' ) === '' ) {
			$userData['user_nicename'] = $login;
		}
		$userData['user_registered'] = gmdate( 'Y-m-d H:i:s' );

		$password = $this->normalizeText( $data['password'] ?? '' );
		if ( $password !== '' ) {
			$userData['user_pass'] = password_hash( $password, PASSWORD_BCRYPT );
		}

		$userId = $users->insert( $userData );
		if ( $userId <= 0 ) {
			throw new LogicException( 'Failed to insert user' );
		}

		$this->writeMeta( $userId, $data['meta'] ?? null );

		return $userId;
	}

	/**
	 * 更新用户核心列与 meta。
	 *
	 * @param int                  $userId 用户 ID
	 * @param array<string, mixed> $data   待更新字段，meta 为可选键
	 * @return int users 表受影响行数
	 */
	public function update( int $userId, array $data ): int {
		$users = new Users();
		if ( $users->get( $userId ) === null ) {
			throw new LogicException( 'User not found' );
		}

		$userData = array();
		foreach ( self::USER_COLUMNS as $column ) {
			if ( ! array_key_exists( $column, $data ) ) {
				continue;
			}
			$userData[ $column ] = in_array( $column, self::INTEGER_COLUMNS, true )
				? $this->normalizeInteger( $data[ $column ] )
				: $this->normalizeText( $data[ $column ] );
		}

		$affected = $userData === array() ? 0 : $users->update( $userData, array( 'ID' => $userId ) );

		if ( array_key_exists( 'meta', $data ) ) {
			$this->writeMeta( $userId, $data['meta'] );
		}

		return $affected;
	}

	/**
	 * 删除用户及其 usermeta。
	 *
	 * @param int $userId 用户 ID
	 * @return int 删除的用户行数
	 */
	public function delete( int $userId ): int {
		$users = new Users();
		if ( $users->get( $userId ) === null ) {
			throw new LogicException( 'User not found' );
		}

		( new UserMeta() )->delete( array( 'user_id' => $userId ) );

		return $users->delete( array( 'ID' => $userId ) );
	}

	/**
	 * 写入用户 meta：跳过非字符串键、空键与特权键。
	 *
	 * @param int   $userId 用户 ID
	 * @param mixed $meta   键到值的映射
	 * @return void 无返回值
	 */
	private function writeMeta( int $userId, mixed $meta ): void {
		if ( ! is_array( $meta ) ) {
			return;
		}

		$table = new UserMeta();
		foreach ( $meta as $key => $value ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( $key === '' ) {
				continue;
			}
			if ( ! $this->isWritableMetaKey( $key ) ) {
				continue;
			}
			$table->setValue( $userId, $key, $value );
		}
	}

	/**
	 * 校验邮箱是否可写入：空邮箱放行，格式非法或已被占用则拒绝创建。
	 *
	 * @param string $email 第三方邮箱
	 * @return string 可写入的邮箱，空邮箱返回空串
	 * @throws InvalidArgumentException 邮箱格式非法或已被占用时抛出
	 */
	private function validateEmail( string $email ): string {
		if ( $email === '' ) {
			return '';
		}
		if ( filter_var( $email, FILTER_VALIDATE_EMAIL ) === false ) {
			throw new InvalidArgumentException( 'invalid email' );
		}
		if ( ( new Users() )->getByEmail( $email ) !== null ) {
			throw new InvalidArgumentException( 'email already exists' );
		}

		return $email;
	}

	/**
	 * 判断 meta key 是否允许经通用更新写入：角色与等级只能由鉴权链路写。
	 *
	 * @param string $key meta 键
	 * @return bool 允许写入返回 true
	 */
	private function isWritableMetaKey( string $key ): bool {
		global $wpdb;

		$protected = array( $wpdb->prefix . 'capabilities', $wpdb->prefix . 'user_level' );

		return ! in_array( $key, $protected, true );
	}
}
