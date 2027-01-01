<?php
declare( strict_types=1 );

namespace App\Auth;

use App\Auth\AuthUser;
use App\Auth\SessionVersion;
use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\DB\Table\Users;
use App\DB\Table\WndAuths;
use App\Http\HttpException;
use App\Http\Request;
use function get_user_meta;

/**
 * 登录与 WP 用户鉴权。
 *
 * 只做与 WordPress 用户表相关的事：按用户名/邮箱/手机号查用户、判 user_status 封禁并
 * 校验密码、按 ID 读 usermeta 的 capabilities 得到角色，以及鉴权失败的 401 / 403。
 * 手机号经 wnd_auths 的 phone 绑定反查 user_id，口径与 wnd-frontend 一致；令牌格式、
 * 校验与续签交给 Token，代际数据交给 SessionVersion，本类编排签发与身份解析。
 */
final class Auth {
	private static string $capabilitiesKey = 'wp_capabilities';

	// 请求级状态：configure() 每请求重置，不跨请求残留。
	private static ?AuthUser $current = null;

	/**
	 * 每请求注入 capabilities 的 meta_key 前缀；重置请求级登录用户。
	 * @param Config $config 应用配置
	 * @return void 无返回值
	 */
	public static function configure( Config $config ): void {
		static::$capabilitiesKey = $config->tablePrefix . 'capabilities';
		static::clearCurrentUser();
	}

	/**
	 * 清空请求级登录用户，保留 capabilities 配置。
	 * configure() 重置身份时复用本方法；只需清身份、不换配置时可直接调用。
	 * @return void 无返回值
	 */
	public static function clearCurrentUser(): void {
		static::$current = null;
	}

	/**
	 * @return ?AuthUser 请求级缓存的当前用户，未读取返回 null
	 */
	public static function getCurrentUser(): ?AuthUser {
		return static::$current;
	}

	/**
	 * 按 ID 取指定用户的身份，供权限函数判断非当前用户。
	 * 先读 users 行排除封禁，再走 get_user_meta 读 capabilities；
	 * 当前用户直接复用请求级缓存，不重复查库。
	 *
	 * @param int $userId 用户 ID
	 * @return ?AuthUser 指定用户的身份，不存在、封禁或无有效角色返回 null
	 */
	public static function getUserById( int $userId ): ?AuthUser {
		if ( static::$current !== null && static::$current->id === $userId ) {
			return static::$current;
		}

		$user = ( new Users() )->get( $userId );
		if ( ! is_array( $user ) || (int) ( $user['user_status'] ?? Users::STATUS_ACTIVE ) === Users::STATUS_BANNED ) {
			return null;
		}

		$caps = get_user_meta( $userId, static::$capabilitiesKey );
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

	/**
	 * 校验明文密码与 WP 用户哈希（phpass / WP 6.8+ bcrypt / 普通 bcrypt）。
	 * @param string $password 明文密码
	 * @param string $hash 存储的密码哈希
	 * @return bool 密码与哈希是否匹配
	 */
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

	/**
	 * 登录：按用户名、邮箱或手机号查用户，校验密码后签发令牌；失败返回 null。
	 * 手机号走 wnd_auths 的 phone 绑定反查 user_id，口径与 wnd-frontend 一致。
	 * 查询全部走表类：本方法在 dispatch() 内执行，全局 $wpdb 已由 Application 设好。
	 * @param string $login 登录名、邮箱或手机号
	 * @param string $password 明文密码
	 * @return ?string 登录成功签发的令牌，凭据错误返回 null；密码正确但账号封禁抛 403
	 */
	public static function login( string $login, string $password ): ?string {
		$user = ( new Users() )->getByLoginOrEmail( $login );

		// 用户名/邮箱未命中且入参是手机号时，按绑定反查；绑定记录的 credential 不参与密码校验。
		if ( ! is_array( $user ) && static::isMobile( $login ) ) {
			$auth   = ( new WndAuths() )->find(
				array(
					'type'       => 'phone',
					'identifier' => $login,
				)
			);
			$userId = is_array( $auth ) ? (int) ( $auth['user_id'] ?? 0 ) : 0;

			if ( $userId > 0 ) {
				$user = ( new Users() )->get( $userId );
			}
		}

		if ( ! is_array( $user ) ) {
			return null;
		}
		if ( ! static::verifyPassword( $password, (string) ( $user['user_pass'] ?? '' ) ) ) {
			return null;
		}
		// 密码通过后才告知封禁，避免不掌握密码的人借登录接口探测账号状态。
		static::assertActiveUser( $user );

		return static::issueToken( (int) $user['ID'] );
	}

	/**
	 * 按用户当前会话代际签发令牌，供登录、注册与第三方登录共用。
	 * @param int $userId 用户 ID，用于读取其当前会话代际
	 * @return string 含当前代际的令牌，改密轮换代际后失效
	 */
	public static function issueToken( int $userId ): string {
		return Token::signToken( $userId, SessionVersion::getCurrentVersion( $userId ) );
	}

	/**
	 * 账号封禁时拒绝签发令牌；供密码登录与第三方登录共用同一提示口径。
	 * @param array<string, mixed> $user users 行
	 * @return void 无返回值，正常返回；封禁抛 403
	 */
	public static function assertActiveUser( array $user ): void {
		if ( (int) ( $user['user_status'] ?? Users::STATUS_ACTIVE ) === Users::STATUS_BANNED ) {
			throw HttpException::forbidden( 'user_banned', __( 'Account is banned', 'wkr' ) );
		}
	}

	/**
	 * 判断是否中国大陆手机号，格式与插件 wnd_is_mobile() 一致。
	 * @param string $login 登录标识
	 * @return bool 是否手机号格式
	 */
	public static function isMobile( string $login ): bool {
		return preg_match( '/^1[3-9]\d{9}$/', $login ) === 1;
	}

	/**
	 * 解析请求令牌并读取身份；过期、伪造或用户不存在时返回 null。
	 * @param Request $request 当前请求
	 * @param Database $database 数据库连接
	 * @return ?AuthUser 鉴权通过的用户，未登录或令牌无效返回 null
	 */
	public static function resolveUser( Request $request, Database $database ): ?AuthUser {
		if ( static::$current !== null ) {
			return static::$current;
		}

		$claims = Token::getRequestClaims( $request );
		if ( $claims === null ) {
			return null;
		}
		// 令牌代际落后于用户当前代际说明密码已变更，旧设备会话一并失效。
		if ( ! $claims->matchesVersion( SessionVersion::getCurrentVersion( $claims->userId ) ) ) {
			return null;
		}

		$user = static::getUserById( $claims->userId );
		if ( $user === null ) {
			return null;
		}
		static::$current = $user;

		return $user;
	}

	/**
	 * @param Request $request 当前请求
	 * @param Database $database 数据库连接
	 * @return AuthUser 鉴权通过的用户，未登录抛 401
	 */
	public static function requireUser( Request $request, Database $database ): AuthUser {
		$user = static::resolveUser( $request, $database );
		if ( $user === null ) {
			throw HttpException::unauthorized( 'unauthorized', '请先登录' );
		}

		return $user;
	}

	/**
	 * @param Request $request 当前请求
	 * @param Database $database 数据库连接
	 * @return AuthUser 具备管理员角色的用户，否则抛 403
	 */
	public static function requireAdministrator( Request $request, Database $database ): AuthUser {
		$user = static::requireUser( $request, $database );
		if ( ! $user->hasRole( 'administrator' ) ) {
			throw HttpException::forbidden( 'forbidden', '需要管理员权限' );
		}

		return $user;
	}

	/**
	 * phpass 便携式哈希（WP 的 $P$ 格式），移植自 wp-includes/class-phpass.php。
	 * @param string $password 明文密码
	 * @param string $setting 哈希设置串
	 * @return string 生成的 phpass 哈希字符串
	 */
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

	/**
	 * phpass 的 6 位编码，固定处理 16 字节摘要。
	 * @param string $input 待编码字节
	 * @param string $itoa64 编码字符集
	 * @return string 编码后的字符串
	 */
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
