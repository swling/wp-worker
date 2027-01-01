<?php
declare( strict_types=1 );

namespace App\Auth;

use App\Auth\Auth;
use App\DB\Table\Users;
use App\DB\Table\WndAuths;
use App\Service\ServiceException;
use App\Service\UserService;
use App\Verification\AuthCodePolicy;
use function __;

/**
 * 用户与设备绑定关系：收口按设备反查账号、按账号读取绑定设备、写入新绑定。
 * 对齐插件 wnd_get_user_by / wnd_get_user_phone / wnd_update_user_email /
 * wnd_update_user_phone 与 Wnd_Auth_DB::update_user_openid。
 *
 * 邮箱权威绑定存于 users.user_email，手机权威绑定存于 wnd_auths(type='phone')；
 * wnd_auths 同时承载验证码记录，写入绑定时按 (type, identifier) 唯一键维护。
 */
final class DeviceBinding {
	/**
	 * 按已归一化的设备地址反查绑定用户行。
	 * @param string $channel email 或 phone
	 * @param string $device  归一化后的设备地址
	 * @return ?array<string, mixed> 用户行，未绑定返回 null
	 */
	public static function findUserByDevice( string $channel, string $device ): ?array {
		$user = $channel === AuthCodePolicy::EMAIL
			? ( new Users() )->getByEmail( $device )
			: static::findUserByPhoneAuth( $device );
		if ( ! is_array( $user ) || (int) ( $user['ID'] ?? 0 ) <= 0 ) {
			return null;
		}

		return $user;
	}

	/**
	 * 按归一化设备定位已绑定账号，未找到时抛业务异常。
	 * @param string $channel email 或 phone
	 * @param string $device  归一化后的设备地址
	 * @return array<string, mixed> 目标用户行
	 */
	public static function requireUserByDevice( string $channel, string $device ): array {
		$user = static::findUserByDevice( $channel, $device );
		if ( $user === null ) {
			throw new ServiceException( 'account_not_found', __( 'Account not found', 'wkr' ) );
		}

		return $user;
	}

	/**
	 * 按手机绑定记录反查用户行。
	 * @param string $device 归一化后的手机号
	 * @return ?array<string, mixed> 用户行，未绑定返回 null
	 */
	private static function findUserByPhoneAuth( string $device ): ?array {
		$auth   = ( new WndAuths() )->find( array( 'type' => AuthCodePolicy::PHONE, 'identifier' => $device ) );
		$userId = is_array( $auth ) ? (int) ( $auth['user_id'] ?? 0 ) : 0;
		if ( $userId <= 0 ) {
			return null;
		}

		return ( new Users() )->get( $userId );
	}

	/**
	 * 读取指定用户在指定通道的权威绑定设备，未绑定返回空串。
	 * 对齐插件 Wnd_Identity::from_user_binding() 的取值来源。
	 * @param int    $userId  用户 ID
	 * @param string $channel email 或 phone
	 * @return string 归一化后的绑定设备，未绑定返回空串
	 */
	public static function getBoundDevice( int $userId, string $channel ): string {
		if ( $channel === AuthCodePolicy::EMAIL ) {
			$user = ( new Users() )->get( $userId );

			return is_array( $user ) ? strtolower( trim( (string) ( $user['user_email'] ?? '' ) ) ) : '';
		}

		$auth = ( new WndAuths() )->find( array( 'type' => $channel, 'user_id' => $userId ) );

		return is_array( $auth ) ? trim( (string) ( $auth['identifier'] ?? '' ) ) : '';
	}

	/**
	 * 绑定或换绑时复核目标用户密码，该通道首次绑定免校验。
	 * 对齐插件 Wnd_Binder 的密码复核。
	 * @param int    $userId   目标用户 ID
	 * @param string $channel  email 或 phone
	 * @param string $password 用户提交的现有密码
	 * @return void 密码错误抛 ServiceException
	 */
	public static function checkPasswordForBinding( int $userId, string $channel, string $password ): void {
		if ( static::getBoundDevice( $userId, $channel ) === '' ) {
			return;
		}

		$user = ( new Users() )->get( $userId );
		$hash = is_array( $user ) ? (string) ( $user['user_pass'] ?? '' ) : '';
		if ( $hash === '' || ! Auth::verifyPassword( $password, $hash ) ) {
			throw new ServiceException( 'invalid_current_password', __( 'Current password is incorrect', 'wkr' ) );
		}
	}

	/**
	 * 将新设备写入用户绑定，替换同通道旧绑定并清理旧记录。
	 * 对齐插件 Wnd_Binder::bind_device() / Wnd_Auth_DB::update_user_openid()；
	 * 邮箱的 wnd_auths 同步走 updateEmailBinding()，与管理端改邮箱共用同一入口。
	 * @param int    $userId  目标用户 ID
	 * @param string $channel email 或 phone
	 * @param string $device  已归一化且已验码的新设备地址
	 * @return void 设备被他人占用或写入失败抛 ServiceException
	 */
	public static function bind( int $userId, string $channel, string $device ): void {
		// 新绑定写入与旧绑定清理放在同一事务，避免写新成功、删旧失败留下双设备归属。
		$GLOBALS['wpdb']->medoo()->transaction( function () use ( $userId, $channel, $device ): void {
			$owner = static::findUserByDevice( $channel, $device );
			if ( $owner !== null && (int) $owner['ID'] !== $userId ) {
				throw new ServiceException( 'device_bound', __( 'Device is already bound to another account', 'wkr' ) );
			}

			$oldDevice = static::getBoundDevice( $userId, $channel );
			if ( $oldDevice === $device ) {
				return;
			}

			if ( $channel === AuthCodePolicy::EMAIL ) {
				( new UserService() )->update( $userId, array( 'user_email' => $device ) );
				static::updateEmailBinding( $userId, $oldDevice, $device );
				// 邮箱绑定已由 updateEmailBinding 收口；直接返回，避开下方手机通道按 identifier 覆写的分支。
				return;
			}

			$auths  = new WndAuths();
			$record = $auths->find( array( 'type' => $channel, 'identifier' => $device ) );
			if ( is_array( $record ) ) {
				$auths->update( array( 'user_id' => $userId ), array( 'ID' => (int) $record['ID'] ) );
			} else {
				$auths->insert(
					array(
						'user_id'    => $userId,
						'identifier' => $device,
						'type'       => $channel,
						'credential' => '',
						'time'       => time(),
					)
				);
			}

			if ( $oldDevice !== '' ) {
				$auths->delete(
					array(
						'type'       => $channel,
						'identifier' => $oldDevice,
						'user_id'    => $userId,
					)
				);
			}
		} );
	}

	/**
	 * 同步 wnd_auths 中的邮箱绑定行：先把新邮箱记录归属到当前用户，再清除旧邮箱记录。
	 * 对齐插件 Wnd_Auth_DB::update_user_openid() 的先写新后删旧顺序：换绑前发码已按
	 * (email, 新邮箱) 占位，先归属可复用该行，写新失败也不会先丢旧绑定。
	 * 供用户自助换绑与管理员改邮箱在 users.user_email 写成功后共用。
	 *
	 * @param int    $userId   用户 ID，用于定位旧绑定与写入新归属
	 * @param string $oldEmail 旧邮箱，为空表示此前无绑定
	 * @param string $newEmail 待写入的新邮箱，为空表示仅解绑
	 * @return void
	 */
	public static function updateEmailBinding( int $userId, string $oldEmail, string $newEmail ): void {
		// wnd_auths 以 (type, identifier) 为唯一键且 identifier 存小写邮箱；两侧一并归一化，
		// 避免管理员提交的原始大小写邮箱留下重复行或删不掉旧行。
		$oldEmail = strtolower( trim( $oldEmail ) );
		$newEmail = strtolower( trim( $newEmail ) );
		// 归一化后相同说明仍是同一邮箱：若继续往下执行，新行归属后会被旧邮箱条件一并删掉。
		if ( $oldEmail === $newEmail ) {
			return;
		}

		$auths = new WndAuths();
		if ( $newEmail !== '' ) {
			$record = $auths->find( array( 'type' => AuthCodePolicy::EMAIL, 'identifier' => $newEmail ) );
			if ( is_array( $record ) ) {
				// 发码阶段已按新邮箱落行，此处只改写归属 user_id，保留该行原有验证码与时间。
				$auths->update( array( 'user_id' => $userId ), array( 'ID' => (int) $record['ID'] ) );
			} else {
				// 管理员直接改邮箱没有前置发码行，补建绑定行；credential 留空表示无待验验证码。
				$auths->insert(
					array(
						'user_id'    => $userId,
						'identifier' => $newEmail,
						'type'       => AuthCodePolicy::EMAIL,
						'credential' => '',
						'time'       => time(),
					)
				);
			}
		}

		if ( $oldEmail !== '' ) {
			// 删除条件额外限定 user_id，确保只解绑当前用户的旧邮箱，不误删他人占用行。
			$auths->delete(
				array(
					'type'       => AuthCodePolicy::EMAIL,
					'identifier' => $oldEmail,
					'user_id'    => $userId,
				)
			);
		}
	}

	/**
	 * 删除指定用户的全部绑定与验证码记录，供管理员删除用户时在同一事务内调用。
	 * wnd_auths 以 (type, identifier) 唯一，残留会阻止同一邮箱、手机或第三方账号重新注册。
	 *
	 * @param int $userId 待删除用户的 ID，按 user_id 定位该用户的全部绑定行
	 * @return void 无返回值
	 */
	public static function deleteUserBindings( int $userId ): void {
		( new WndAuths() )->delete( array( 'user_id' => $userId ) );
	}
}
