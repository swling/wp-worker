<?php
declare( strict_types=1 );

namespace App\Service;

use App\Auth\DeviceBinding;
use App\Auth\PasswordHash;
use App\Auth\SessionVersion;
use App\DB\Table\UserMeta;
use App\DB\Table\Users;
use App\DB\Table\WndUsers;
use App\SiteOptions;
use App\Service\ServiceException;
use App\Service\UserFields;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use function __;
use function has_role;
use function update_user_meta;

/**
 * 用户写入服务：用户核心列与 usermeta 一起更新，删除时连带清理账户统计与设备绑定。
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
	 * 新建用户及其 meta，登录名必填且唯一，密码必填且哈希后写入。
	 *
	 * @param array<string, mixed> $data user_login 与 password 必填（密码至少 6 个字符、不超过 4096 字节），role 可选（不传则按站点 default_role），meta 为可选键
	 * @return int 新用户 ID
	 */
	public function create( array $data ): int {
		// 主表、角色与 meta 在同一事务里写，附属数据失败时一并回滚主表，不留空壳用户。
		return $this->runInTransaction( function () use ( $data ): int {
			// 登录名必填且唯一，重复直接拒绝；清洗放在查重前，保证查重与落库同一口径。
			$login = UserFields::sanitizeLogin( $this->normalizeText( $data['user_login'] ?? '' ) );
			if ( $login === '' ) {
				throw new InvalidArgumentException( 'user_login is required' );
			}

			static::checkLoginAvailable( $login );
			if ( array_key_exists( 'role', $data ) ) {
				$role = $this->normalizeText( $data['role'] );
				static::checkRole( $role );
			} else {
				$role = static::getDefaultRole();
			}
			$users = new Users();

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
			if ( ( $userData['display_name'] ?? '' ) === '' ) {
				$userData['display_name'] = $login;
			}
			if ( ( $userData['user_nicename'] ?? '' ) === '' ) {
				// 登录名允许 60 字符，派生别名先按列宽 50 取前段再清洗，对齐 WordPress wp_insert_user。
				$userData['user_nicename'] = substr( $login, 0, UserFields::NICENAME_MAX_LENGTH );
			}
			$userData['user_registered'] = gmdate( 'Y-m-d H:i:s' );
			$userData['user_email']      = $this->validateEmail( $userData['user_email'] ?? '' );
			$userData                    = UserFields::sanitizeCoreColumns( $userData );

			// 禁止空密码建号：没有后续激活或重置闭环时，空哈希会造出永不可登录的账号。
			$password = $this->normalizeText( $data['password'] ?? '' );
			static::checkPasswordLength( $password );
			$userData['user_pass'] = PasswordHash::hashPassword( $password );

			$userId = $users->insert( $userData );
			if ( $userId <= 0 ) {
				throw new RuntimeException( 'Failed to insert user' );
			}

			// 主表成功后再写角色与 meta。
			$this->writeRole( $userId, $role );
			$this->writeMeta( $userId, $data['meta'] ?? null );

			return $userId;
		} );
	}

	/**
	 * 校验新密码长度与二次确认，注册与重置密码共用；绑定/换绑的密码复核走 DeviceBinding::checkPasswordForBinding()。
	 * @param string $password     新密码明文
	 * @param string $confirmation 二次确认密码
	 * @return void 不合法抛 422
	 */
	public static function checkNewPassword( string $password, string $confirmation ): void {
		$password     = PasswordHash::normalizePassword( $password );
		$confirmation = PasswordHash::normalizePassword( $confirmation );
		static::checkPasswordLength( $password );
		if ( $password !== $confirmation ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'password_confirmation' => __( 'Passwords do not match', 'wkr' ) ) );
		}
	}

	/**
	 * 校验密码长度，建号与注册/改密共用同一口径。
	 * 下限按 UTF-8 字符数计，与「至少 6 个字符」提示一致；上限按字节计，与 PasswordHash 的字节上限一致。
	 * @param string $password 已归一化首尾空白的密码明文，空串按过短处理
	 * @return void 过短或超长抛 422
	 */
	private static function checkPasswordLength( string $password ): void {
		if ( UserFields::characterLength( $password ) < 6 ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'password' => __( 'Password must be at least 6 characters', 'wkr' ) ) );
		}
		if ( strlen( $password ) > PasswordHash::MAX_PASSWORD_BYTES ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'password' => __( 'Password is too long', 'wkr' ) ) );
		}
	}

	/**
	 * 校验登录名尚未被占用。
	 * @param string $login 登录名
	 * @return void 已存在抛 ServiceException
	 */
	public static function checkLoginAvailable( string $login ): void {
		if ( ( new Users() )->getByLogin( $login ) !== null ) {
			$message = __( 'Username already exists', 'wkr' );
			throw new ServiceException( 'user_login_exists', $message, 422, array( 'user_login' => $message ) );
		}
	}

	/**
	 * 更新用户核心列、密码、角色与 meta。
	 *
	 * @param int                  $userId 用户 ID
	 * @param array<string, mixed> $data   待更新字段，password 为明文，meta 为可选键
	 * @return int users 表受影响行数
	 */
	public function update( int $userId, array $data ): int {
		// 主表、会话代际、角色与 meta 在同一事务里写，任一步失败都不留半更新状态。
		return $this->runInTransaction( function () use ( $userId, $data ): int {
			// 目标用户必须存在。
			$users = new Users();
			if ( $users->get( $userId ) === null ) {
				throw new ServiceException( 'user_not_found', __( 'User not found', 'wkr' ) );
			}

			$role = '';
			if ( array_key_exists( 'role', $data ) ) {
				$role = $this->normalizeText( $data['role'] );
				static::checkRole( $role );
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
				// 空串沿用「不改密码」语义，只有确要改密才走与建号/注册/改密一致的长度校验。
				if ( $password !== '' ) {
					static::checkPasswordLength( $password );
					$userData['user_pass'] = PasswordHash::hashPassword( $password );
				}
			}

			$userData = UserFields::sanitizeCoreColumns( $userData );

			// 核心列落库，无列变更时不碰主表。
			$affected = $userData === array() ? 0 : $users->update( $userData, array( 'ID' => $userId ) );
			// 密码变更后轮换代际，使此前签发的令牌在所有设备上失效。
			if ( isset( $userData['user_pass'] ) ) {
				SessionVersion::rotateVersion( $userId );
			}

			// 角色与 meta 按是否传入独立处理，本次未传则不动。
			if ( array_key_exists( 'role', $data ) ) {
				$this->writeRole( $userId, $role );
			}

			if ( array_key_exists( 'meta', $data ) ) {
				$this->writeMeta( $userId, $data['meta'] );
			}

			return $affected;
		} );
	}

	/**
	 * 更新用户封禁状态：写 users.user_status 整数列，对外使用 banned / active。
	 *
	 * 目标必须存在，管理员不可被封禁；状态值只允许 banned / active。状态列声明在
	 * Users 上，Row 写库时统一失效行缓存并发出状态迁移钩子。
	 *
	 * @param int    $userId 目标用户 ID，用于定位行
	 * @param string $status 目标状态名，映射为 user_status 的 0 / 1
	 * @return int 实际改动行数，0 表示值未变化；目标不存在抛异常
	 */
	public function updateStatus( int $userId, string $status ): int {
		if ( ! in_array( $status, array( 'banned', 'active' ), true ) ) {
			throw new ServiceException( 'unknown_status', __( 'Unknown status', 'wkr' ) );
		}

		$users = new Users();
		$user  = $users->get( $userId );
		if ( $user === null ) {
			throw new ServiceException( 'user_not_found', __( 'User not found', 'wkr' ) );
		}

		if ( $status === 'banned' && has_role( 'administrator', $userId ) ) {
			throw new ServiceException( 'cannot_ban_administrator', __( 'Cannot ban an administrator', 'wkr' ) );
		}

		return $users->update(
			array( 'user_status' => Users::statusCodeFromName( $status ) ),
			array( 'ID' => $userId )
		);
	}

	/**
	 * 删除用户及其 usermeta 与 wnd_users 账户行，余额非零时拒绝删除。
	 *
	 * @param int $userId 用户 ID
	 * @return int 删除的用户行数
	 * @throws ServiceException 用户不存在或账户余额未结清时抛出
	 */
	public function delete( int $userId ): int {
		// 先删关联再删主表放在同一事务，避免主表删除失败后留下孤儿账户行或无角色与 meta 的空壳用户。
		return $this->runInTransaction( function () use ( $userId ): int {
			$users = new Users();
			if ( $users->get( $userId ) === null ) {
				throw new ServiceException( 'user_not_found', __( 'User not found', 'wkr' ) );
			}

			$wndUsers = new WndUsers();
			$account  = $wndUsers->find( array( 'user_id' => $userId ) );
			// 对齐插件 wnd_can_delete_user 的余额检测：须由管理员先手动结清余额，
			// 交易记录得以保留，避免余额随账号消失后无从追溯。
			if ( is_array( $account ) && (float) ( $account['balance'] ?? 0 ) !== 0.0 ) {
				throw new ServiceException( 'balance_not_zero', __( 'Account balance must be cleared before deletion', 'wkr' ) );
			}
			if ( is_array( $account ) ) {
				$wndUsers->delete( array( 'user_id' => $userId ) );
			}

			( new UserMeta() )->delete( array( 'user_id' => $userId ) );
			$deleted = $users->delete( array( 'ID' => $userId ) );
			// 绑定表写库收口在 DeviceBinding，这里只做编排：删除与解绑同事务，
			// 避免任何 UserService::delete() 调用方漏清绑定，留下阻止设备重注册的僵尸行。
			DeviceBinding::deleteUserBindings( $userId );

			return $deleted;
		} );
	}

	/**
	 * 新用户默认角色：取 WordPress default_role 选项，仅接受框架声明的角色；
	 * WP 默认的 subscriber 或未配置时回落到框架最低角色 author。
	 *
	 * @return string 角色名
	 */
	private static function getDefaultRole(): string {
		$role = SiteOptions::getDefaultRole();

		if ( isset( static::ROLE_LEVELS[ $role ] ) ) {
			return $role;
		}

		return 'author';
	}

	/**
	 * 校验角色名是否在框架声明的三种角色内；写库前调用，避免非法角色留下脏数据。
	 *
	 * @param string $role 角色名
	 * @return void 非法角色抛 ServiceException
	 */
	private static function checkRole( string $role ): void {
		if ( ! isset( static::ROLE_LEVELS[ $role ] ) ) {
			throw new ServiceException( 'unknown_role', __( 'Unknown role', 'wkr' ) );
		}
	}

	/**
	 * 写入角色与等级：角色合法性由调用方写库前经 checkRole() 校验。
	 *
	 * @param int $userId 用户 ID
	 * @param string $role 角色名
	 * @return void 无返回值
	 */
	private function writeRole( int $userId, string $role ): void {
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
	 * 校验邮箱是否可写入：空邮箱放行，统一小写，格式非法、超列宽或已被他人占用则拒绝。
	 *
	 * @param string $email         待校验邮箱
	 * @param int    $excludeUserId 判重时排除的用户 ID，更新时传自身
	 * @return string 可写入的小写邮箱，空邮箱返回空串
	 * @throws ServiceException 邮箱格式非法、超过列宽或已被他人占用时抛出
	 */
	private function validateEmail( string $email, int $excludeUserId = 0 ): string {
		$email = UserFields::normalizeEmail( $email );
		if ( $email === '' ) {
			return '';
		}
		if ( strlen( $email ) > UserFields::EMAIL_MAX_LENGTH || filter_var( $email, FILTER_VALIDATE_EMAIL ) === false ) {
			$message = __( 'Invalid email', 'wkr' );
			throw new ServiceException( 'invalid_email', $message, 422, array( 'user_email' => $message ) );
		}
		$existing = ( new Users() )->getByEmail( $email );
		if ( $existing !== null && (int) $existing['ID'] !== $excludeUserId ) {
			$message = __( 'User email already exists', 'wkr' );
			throw new ServiceException( 'user_email_exists', $message, 422, array( 'user_email' => $message ) );
		}

		return $email;
	}

	/**
	 * 判断 meta key 是否允许经通用更新写入：角色、等级与令牌代际只由鉴权链路写，
	 * wnd_meta 只走子键写入通道。
	 *
	 * @param string $key 提交的 meta 键，供 writeMeta 决定是否落库
	 * @return bool 允许经通用 meta 数组写入返回 true
	 */
	private function isWritableMetaKey( string $key ): bool {
		global $wpdb;

		// wnd_meta 以数组子键存头像、简介等资料，通用 meta 整行提交会覆写未包含的子键；
		// 资料写入必须走 wkr_update_user_meta() 的子键语义，故与特权键一同挡掉。
		$protected = array(
			$wpdb->prefix . 'capabilities',
			$wpdb->prefix . 'user_level',
			SessionVersion::META_KEY,
			'wnd_meta',
		);

		return ! in_array( $key, $protected, true );
	}

	/**
	 * 经当前数据库连接执行事务，使主表、角色与 meta 写入具备原子性；嵌套调用加入外层事务。
	 *
	 * @param Closure $action 原子执行的写操作
	 * @return mixed 闭包返回值
	 */
	private function runInTransaction( Closure $action ): mixed {
		return $GLOBALS['wpdb']->medoo()->transaction( $action );
	}
}
