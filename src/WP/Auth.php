<?php
declare( strict_types=1 );

namespace App\WP;

use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\Http\HttpException;
use App\Http\Request;

/**
 * 登录与 WP 用户鉴权。
 *
 * 只做与 WordPress 用户表相关的事：按用户名/邮箱查 users 校验密码、按 ID 读
 * usermeta 的 capabilities 得到角色，以及鉴权失败的 401 / 403。令牌的签发、
 * 校验与续签全部交给 Token，本类只从它拿到用户 ID。
 */
final class Auth {
	private static string $capabilitiesKey = 'wp_capabilities';

	// 请求级状态：configure() 每请求重置，不跨请求残留。
	private static ?AuthUser $current = null;

	// 每请求注入 capabilities 的 meta_key 前缀；重置请求级登录用户。
	public static function configure( Config $config ): void {
		static::$capabilitiesKey = $config->tablePrefix . 'capabilities';
		static::$current         = null;
	}

	public static function currentUser(): ?AuthUser {
		return static::$current;
	}

	// 校验明文密码与 WP 用户哈希（phpass / WP 6.8+ bcrypt / 普通 bcrypt）。
	public static function verifyPassword( string $password, string $hash ): bool {
		if ( strlen( $password ) > 4096 ) {
			return false;
		}

		if ( str_starts_with( $hash, '$wp$' ) ) {
			$derived = base64_encode( hash_hmac( 'sha384', $password, 'wp-sha384', true ) );
			return password_verify( $derived, substr( $hash, 3 ) );
		}

		if ( str_starts_with( $hash, '$P$' ) || str_starts_with( $hash, '$H$' ) ) {
			return hash_equals( $hash, static::phpassHash( $password, $hash ) );
		}

		return password_verify( $password, $hash );
	}

	// 登录：按用户名或邮箱查用户，校验密码后签发令牌；失败返回 null。
	public static function login( Database $database, string $login, string $password ): ?string {
		$user = $database->connection()->get(
			'users',
			array( 'ID', 'user_pass' ),
			array(
				'OR' => array(
					'user_login' => $login,
					'user_email' => $login,
				),
			)
		);

		if ( ! is_array( $user ) ) {
			return null;
		}
		if ( ! static::verifyPassword( $password, (string) ( $user['user_pass'] ?? '' ) ) ) {
			return null;
		}

		return Token::sign( (int) $user['ID'] );
	}

	// 解析请求令牌并读取身份；过期、伪造或用户不存在时返回 null。
	public static function user( Request $request, Database $database ): ?AuthUser {
		$claims = Token::claimsFromRequest( $request );
		if ( $claims === null ) {
			return null;
		}

		$user = static::loadUser( $database, $claims['id'] );
		if ( $user === null ) {
			return null;
		}
		static::$current = $user;

		return $user;
	}

	public static function requireUser( Request $request, Database $database ): AuthUser {
		$user = static::user( $request, $database );
		if ( $user === null ) {
			throw HttpException::unauthorized( 'unauthorized', '请先登录' );
		}

		return $user;
	}

	public static function requireAdministrator( Request $request, Database $database ): AuthUser {
		$user = static::requireUser( $request, $database );
		if ( ! $user->hasRole( 'administrator' ) ) {
			throw HttpException::forbidden( 'forbidden', '需要管理员权限' );
		}

		return $user;
	}

	// 角色读取：wp_usermeta 中 prefix + capabilities 的序列化数组。
	private static function loadUser( Database $database, int $userId ): ?AuthUser {
		$meta = $database->connection()->get(
			'usermeta',
			'meta_value',
			array(
				'user_id'  => $userId,
				'meta_key' => static::$capabilitiesKey,
			)
		);
		if ( ! is_string( $meta ) || $meta === '' ) {
			return null;
		}

		$caps = unserialize( $meta, array( 'allowed_classes' => false ) );
		if ( ! is_array( $caps ) ) {
			return null;
		}

		$roles = array();
		foreach ( $caps as $role => $enabled ) {
			if ( is_string( $role ) && $enabled ) {
				$roles[] = $role;
			}
		}

		return new AuthUser( $userId, $roles );
	}

	// phpass 便携式哈希（WP 的 $P$ 格式），移植自 wp-includes/class-phpass.php。
	private static function phpassHash( string $password, string $setting ): string {
		$itoa64 = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
		if ( strlen( $setting ) < 12 ) {
			return '*';
		}

		$count = strpos( $itoa64, $setting[3] );
		if ( $count < 7 || $count > 30 ) {
			return '*';
		}

		$count = 1 << $count;
		$salt  = substr( $setting, 4, 8 );
		if ( strlen( $salt ) !== 8 ) {
			return '*';
		}

		$hash = md5( $salt . $password, true );
		do {
			$hash = md5( $hash . $password, true );
		} while ( --$count );

		return substr( $setting, 0, 12 ) . static::encode64( $hash, $itoa64 );
	}

	// phpass 的 6 位编码，固定处理 16 字节摘要。
	private static function encode64( string $input, string $itoa64 ): string {
		$output = '';
		$i      = 0;
		do {
			$value = ord( $input[ $i++ ] );
			$output .= $itoa64[ $value & 0x3f ];
			if ( $i < 16 ) {
				$value |= ord( $input[ $i ] ) << 8;
			}
			$output .= $itoa64[ ( $value >> 6 ) & 0x3f ];
			if ( $i++ >= 16 ) {
				break;
			}
			if ( $i < 16 ) {
				$value |= ord( $input[ $i ] ) << 16;
			}
			$output .= $itoa64[ ( $value >> 12 ) & 0x3f ];
			if ( $i++ >= 16 ) {
				break;
			}
			$output .= $itoa64[ ( $value >> 18 ) & 0x3f ];
		} while ( $i < 16 );

		return $output;
	}
}
