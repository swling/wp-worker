<?php
declare( strict_types=1 );

namespace App\Auth;

use App\Auth\Auth;
use App\DB\Table\Users;
use App\DB\Table\WndAuths;
use App\Service\UserService;
use LogicException;
use PDOException;
use RuntimeException;
use function update_user_meta;
use function wkr_update_user_meta;

/**
 * 第三方 openID 与 WordPress 用户的绑定、创建与登录。
 *
 * 与 wnd-frontend 的 Wnd_Social_Login_Handler 共用 wnd_auths 表与用户字段口径：
 * 已有绑定直接取出用户 ID；没有绑定时按站点默认角色创建用户并写入绑定。
 * 依赖 WP 数据表与 meta 格式，数据访问走 src/DB/Table/。
 */
final class SocialLogin {
	/**
	 * login() 支持的资料字段与默认值；调用方只传需要覆盖的键。
	 */
	private const DEFAULT_OPTIONS = array(
		'open_id'      => '',
		'display_name' => '',
		'avatar_url'   => '',
		'email'        => '',
	);

	/**
	 * 按第三方类型与 openID 登录，不存在则创建用户。
	 *
	 * @param string $type 第三方类型，如 google
	 * @param array{open_id?: string, display_name?: string, avatar_url?: string, email?: string} $options 第三方身份与资料，字段见 DEFAULT_OPTIONS
	 * @return int WordPress 用户 ID
	 * @throws LogicException 关键参数为空时抛出
	 * @throws RuntimeException 用户创建或绑定失败时抛出
	 * @throws ServiceException 第三方邮箱非法或已占用时抛出
	 * @throws \App\Http\HttpException 绑定用户已封禁时抛 403
	 */
	public static function login( string $type, array $options ): int {
		$options = array_merge( static::DEFAULT_OPTIONS, $options );
		$openId  = $options['open_id'];

		if ( $type === '' ) {
			throw new LogicException( 'invalid_social_identity' );
		}
		if ( ! is_string( $openId ) || $openId === '' ) {
			throw new LogicException( 'invalid_social_identity' );
		}

		$auths  = new WndAuths();
		$record = $auths->find(
			array(
				'type'       => $type,
				'identifier' => $openId,
			)
		);

		if ( $record !== null ) {
			$userId = (int) ( $record['user_id'] ?? 0 );
			$users  = new Users();
			$user   = $users->get( $userId );
			if ( $user !== null ) {
				Auth::assertActiveUser( $user );
				static::syncAvatar( $userId, (string) ( $options['avatar_url'] ?? '' ) );
				return $userId;
			}

			// 绑定记录还在但用户已删除：清掉旧绑定，按新用户重建。
			$auths->delete( array( 'ID' => (int) ( $record['ID'] ?? 0 ) ) );
		}

		return static::createAndBind( $type, $openId, $options );
	}

	/**
	 * 在同一事务中建用户并写绑定；并发冲突时回查已有绑定。
	 *
	 * @param string $type 第三方类型
	 * @param string $openId 第三方用户唯一标识
	 * @param array{open_id: string, display_name: string, avatar_url: string, email: string} $options 已合并默认值的新用户资料
	 * @return int WordPress 用户 ID
	 * @throws RuntimeException 绑定失败时抛出
	 */
	private static function createAndBind( string $type, string $openId, array $options ): int {
		$userId = 0;
		$db     = $GLOBALS['wpdb']->medoo();

		try {
			$db->transaction( function () use ( &$userId, $type, $openId, $options ): void {
				$userId = static::createUser(
					(string) ( $options['display_name'] ?? '' ),
					(string) ( $options['avatar_url'] ?? '' ),
					(string) ( $options['email'] ?? '' )
				);

				$bound = ( new WndAuths() )->insert(
					array(
						'user_id'    => $userId,
						'identifier' => $openId,
						'type'       => $type,
						'credential' => '',
						'time'       => time(),
					)
				);

				if ( $bound === 0 ) {
					throw new RuntimeException( 'social_bind_failed' );
				}
			} );
		} catch ( PDOException $e ) {
			// 唯一键冲突说明另一个请求已建好绑定，回查复用该用户。
			$record = ( new WndAuths() )->find(
				array(
					'type'       => $type,
					'identifier' => $openId,
				)
			);
			if ( $record === null ) {
				throw $e;
			}

			$userId = (int) ( $record['user_id'] ?? 0 );
		}

		return $userId;
	}

	/**
	 * 创建 WordPress 用户及最小必要 meta。
	 *
	 * @param string $displayName 展示名
	 * @param string $avatarUrl 头像地址
	 * @param string $email 邮箱，校验通过且未被占用才写入
	 * @return int 新用户 ID
	 * @throws ServiceException 登录名重复、邮箱非法或已占用时抛出
	 * @throws RuntimeException 用户创建失败时抛出
	 */
	private static function createUser( string $displayName, string $avatarUrl, string $email ): int {
		$login   = static::generateLogin();
		$service = new UserService();

		$name = $displayName !== '' ? $displayName : $login;
		$id   = $service->create(
			array(
				'user_login'    => $login,
				'password'      => bin2hex( random_bytes( 32 ) ),
				'user_nicename' => $login,
				'user_email'    => $email,
				'display_name'  => $name,
			)
		);

		static::writeMeta( $id, $name, $avatarUrl );

		return $id;
	}

	/**
	 * 写入新用户昵称与第三方头像；角色与等级由 UserService 统一写入。
	 *
	 * @param int $userId 新用户 ID
	 * @param string $name 昵称
	 * @param string $avatarUrl 第三方头像地址，为空时不写
	 * @return void 无返回值
	 */
	private static function writeMeta( int $userId, string $name, string $avatarUrl ): void {
		update_user_meta( $userId, 'nickname', $name );

		if ( $avatarUrl === '' ) {
			return;
		}

		wkr_update_user_meta( $userId, 'avatar_url', $avatarUrl );
	}

	/**
	 * 头像变化时同步到 wnd_meta；值未变不写库。
	 *
	 * @param int $userId 用户 ID
	 * @param string $avatarUrl 第三方头像地址，为空时不处理
	 * @return void 无返回值
	 */
	private static function syncAvatar( int $userId, string $avatarUrl ): void {
		if ( $avatarUrl === '' ) {
			return;
		}

		wkr_update_user_meta( $userId, 'avatar_url', $avatarUrl );
	}

	/**
	 * 生成不与 Wnd 插件冲突的随机登录名。
	 *
	 * @return string 登录名
	 */
	private static function generateLogin(): string {
		return 'user_' . bin2hex( random_bytes( 8 ) );
	}
}
