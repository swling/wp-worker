<?php
declare( strict_types=1 );

namespace App\Auth;

use App\Auth\Token;
use function get_user_meta;
use function update_user_meta;

/**
 * 令牌会话代际：只负责读写与轮换 user meta 中的代际值。
 *
 * 密码变更时轮换代际，使此前签发的全部令牌失效；签发由 Auth 编排 Token 执行，
 * 比对由 TokenClaims 执行，本类不碰令牌载荷。未轮换的账号使用默认代际。
 */
final class SessionVersion {
	/** @var string 代际 meta 键 */
	public const META_KEY = 'wkr_token_version';

	/** @var string 未轮换时的默认代际 */
	public const DEFAULT_VERSION = Token::DEFAULT_VERSION;

	/**
	 * 读取当前代际，未设置或非十六进制字符串时回落到默认代际。
	 * @param int $userId 用户 ID，用于定位该用户的代际 meta
	 * @return string 当前代际，供签发或比对令牌；未设置时返回默认代际
	 */
	public static function getCurrentVersion( int $userId ): string {
		$version = get_user_meta( $userId, static::META_KEY );

		return is_string( $version ) && preg_match( Token::VERSION_PATTERN, $version ) === 1
			? $version
			: static::DEFAULT_VERSION;
	}

	/**
	 * 轮换代际：供密码变更调用，一次覆盖该用户在所有设备上的旧令牌。
	 * @param int $userId 用户 ID，用于写入该用户的代际 meta
	 * @return string 新代际，供生成新令牌时纳入签名
	 */
	public static function rotateVersion( int $userId ): string {
		$version = bin2hex( random_bytes( 8 ) );
		update_user_meta( $userId, static::META_KEY, $version );

		return $version;
	}
}
