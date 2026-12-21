<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\UserMeta;
use App\DB\Table\Users;
use InvalidArgumentException;
use LogicException;
use function has_role;
use function update_user_meta;

/**
 * 用户写入服务：用户核心列与 usermeta 一起更新。
 */
final class UserService extends AbstractService {
	/** @var array<int, string> */
	private const USER_COLUMNS = array( 'user_nicename', 'user_email', 'user_url', 'display_name', 'user_status' );

	/** @var array<int, string> */
	private const INTEGER_COLUMNS = array( 'user_status' );

	/** @var array<string, int> 角色到 WordPress user_level 的映射 */
	private const ROLE_LEVELS = array(
		'author'        => 2,
		'editor'        => 7,
		'administrator' => 10,
	);

	/**
	 * 新建用户及其 meta，登录名必填且唯一，密码哈希后写入。
	 *
	 * @param array<string, mixed> $data user_login 必填，password 可选明文，role 与 meta 为可选键
	 * @return int 新用户 ID
	 */
	public function create( array $data ): int {
		// 登录名必填且唯一，重复直接拒绝。
		$login = $this->normalizeText( $data['user_login'] ?? '' );
		if ( $login === '' ) {
			throw new InvalidArgumentException( 'user_login is required' );
		}

		$users = new Users();
		if ( $users->getByLogin( $login ) !== null ) {
			throw new ServiceException( 'user_login_exists', 'User login already exists' );
		}

		// 收集核心列：校验邮箱，补显示名与别名的缺省值及注册时间。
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

		// 明文密码哈希后写入，主表落库失败即终止。
		$password = $this->normalizeText( $data['password'] ?? '' );
		if ( $password !== '' ) {
			$userData['user_pass'] = password_hash( $password, PASSWORD_BCRYPT );
		}

		$userId = $users->insert( $userData );
		if ( $userId <= 0 ) {
			throw new LogicException( 'Failed to insert user' );
		}

		// 主表成功后再写角色与 meta。
		if ( array_key_exists( 'role', $data ) ) {
			$this->writeRole( $userId, $this->normalizeText( $data['role'] ) );
		}
		$this->writeMeta( $userId, $data['meta'] ?? null );

		return $userId;
	}

	/**
	 * 更新用户核心列、密码、角色与 meta。
	 *
	 * @param int                  $userId 用户 ID
	 * @param array<string, mixed> $data   待更新字段，password 为明文，meta 为可选键
	 * @return int users 表受影响行数
	 */
	public function update( int $userId, array $data ): int {
		// 目标用户必须存在。
		$users = new Users();
		if ( $users->get( $userId ) === null ) {
			throw new ServiceException( 'user_not_found', 'User not found' );
		}

		// 收集核心列：传了邮箱才判重（排除自身），传了密码才改哈希。
		$userData = array();
		foreach ( self::USER_COLUMNS as $column ) {
			if ( ! array_key_exists( $column, $data ) ) {
				continue;
			}
			$userData[ $column ] = in_array( $column, self::INTEGER_COLUMNS, true )
				? $this->normalizeInteger( $data[ $column ] )
				: $this->normalizeText( $data[ $column ] );
		}
		if ( array_key_exists( 'user_email', $userData ) ) {
			$userData['user_email'] = $this->validateEmail( $userData['user_email'], $userId );
		}
		if ( array_key_exists( 'password', $data ) ) {
			$password = $this->normalizeText( $data['password'] );
			if ( $password !== '' ) {
				$userData['user_pass'] = password_hash( $password, PASSWORD_BCRYPT );
			}
		}

		// 核心列落库，无列变更时不碰主表。
		$affected = $userData === array() ? 0 : $users->update( $userData, array( 'ID' => $userId ) );

		// 角色与 meta 按是否传入独立处理，本次未传则不动。
		if ( array_key_exists( 'role', $data ) ) {
			$this->writeRole( $userId, $this->normalizeText( $data['role'] ) );
		}

		if ( array_key_exists( 'meta', $data ) ) {
			$this->writeMeta( $userId, $data['meta'] );
		}

		return $affected;
	}

	/**
	 * 更新用户封禁状态：写 status usermeta，对齐插件的 banned / ok 语义。
	 *
	 * 目标必须存在，管理员不可被封禁；状态值只允许 banned / ok，未发生变化时
	 * 不写库。状态写走 update_user_meta，由 Row 写方法统一失效 usermeta 代际。
	 *
	 * @param int    $userId 用户 ID
	 * @param string $status 目标状态，banned 或 ok
	 * @return int 写入的 meta 行数，未变化返回 0
	 */
	public function updateStatus( int $userId, string $status ): int {
		if ( ! in_array( $status, array( 'banned', 'ok' ), true ) ) {
			throw new ServiceException( 'unknown_status', 'Unknown status' );
		}

		$users = new Users();
		$user  = $users->get( $userId );
		if ( $user === null ) {
			throw new ServiceException( 'user_not_found', 'User not found' );
		}

		if ( $status === 'banned' && has_role( 'administrator', $userId ) ) {
			throw new ServiceException( 'cannot_ban_administrator', 'Cannot ban an administrator' );
		}

		return update_user_meta( $userId, 'status', $status );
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
			throw new ServiceException( 'user_not_found', 'User not found' );
		}

		( new UserMeta() )->delete( array( 'user_id' => $userId ) );

		return $users->delete( array( 'ID' => $userId ) );
	}

	/**
	 * 写入角色与等级：只接受框架声明的三种角色。
	 *
	 * @param int $userId 用户 ID
	 * @param string $role 角色名
	 * @return void 无返回值，非法角色抛 ServiceException
	 */
	private function writeRole( int $userId, string $role ): void {
		if ( ! isset( static::ROLE_LEVELS[ $role ] ) ) {
			throw new ServiceException( 'unknown_role', 'Unknown role' );
		}

		global $wpdb;

		update_user_meta( $userId, $wpdb->prefix . 'capabilities', array( $role => true ) );
		update_user_meta( $userId, $wpdb->prefix . 'user_level', static::ROLE_LEVELS[ $role ] );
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
			update_user_meta( $userId, $key, $value );
		}
	}

	/**
	 * 校验邮箱是否可写入：空邮箱放行，格式非法或已被他人占用则拒绝。
	 *
	 * @param string $email         待校验邮箱
	 * @param int    $excludeUserId 判重时排除的用户 ID，更新时传自身
	 * @return string 可写入的邮箱，空邮箱返回空串
	 * @throws ServiceException 邮箱格式非法或已被他人占用时抛出
	 */
	private function validateEmail( string $email, int $excludeUserId = 0 ): string {
		if ( $email === '' ) {
			return '';
		}
		if ( filter_var( $email, FILTER_VALIDATE_EMAIL ) === false ) {
			throw new ServiceException( 'invalid_email', 'Invalid email' );
		}
		$existing = ( new Users() )->getByEmail( $email );
		if ( $existing !== null && (int) $existing['ID'] !== $excludeUserId ) {
			throw new ServiceException( 'user_email_exists', 'User email already exists' );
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
