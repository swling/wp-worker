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
	 * 对齐插件 Wnd_Binder::bind_device() / Wnd_Auth_DB::update_user_openid()。
	 * @param int    $userId  目标用户 ID
	 * @param string $channel email 或 phone
	 * @param string $device  已归一化且已验码的新设备地址
	 * @return void 设备被他人占用或写入失败抛 ServiceException
	 */
	public static function bind( int $userId, string $channel, string $device ): void {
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
	}
}
