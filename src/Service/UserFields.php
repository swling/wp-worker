<?php
declare( strict_types=1 );

namespace App\Service;

use App\Service\ServiceException;
use function __;

/**
 * 用户核心字段清洗：只做归一化、格式与列宽校验，不查库、不判权限、不写库。
 * 供 UserService 写入前与各入口字段解析共用，避免同一字段出现多套清洗口径。
 */
final class UserFields {
	/** @var int users.user_login 列宽，对齐 WordPress */
	public const LOGIN_MAX_LENGTH = 60;

	/** @var int users.user_nicename 列宽，对齐 WordPress */
	public const NICENAME_MAX_LENGTH = 50;

	/** @var int users.user_email 列宽 */
	public const EMAIL_MAX_LENGTH = 100;

	/** @var int users.user_url 列宽 */
	public const URL_MAX_LENGTH = 100;

	/** @var int users.display_name 列宽 */
	public const DISPLAY_NAME_MAX_LENGTH = 250;

	/**
	 * 归一化邮箱：去空白并转小写，与 wnd_auths 绑定口径一致；格式与列宽校验由调用方按自身异常口径执行。
	 *
	 * @param string $email 来自表单或验证码地址的邮箱输入，归一化后才能与绑定表已有键匹配
	 * @return string 供判重、写库与绑定查找使用的邮箱键，空串表示调用方按空邮箱处理
	 */
	public static function normalizeEmail( string $email ): string {
		return strtolower( trim( $email ) );
	}

	/**
	 * 清洗登录名，对齐 WordPress sanitize_user( $username, true )：
	 * 去脚本块、标签、百分号编码与 HTML 实体，仅保留 ASCII 字母数字及 _ . - @，合并空白。
	 *
	 * @param string $login 来自注册或管理端表单的原始登录名，清洗后再做查重与落库
	 * @return string 可直接查重并写入 users.user_login 的值，超长抛 422 并带字段错误
	 */
	public static function sanitizeLogin( string $login ): string {
		$login = preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', '', $login ) ?? '';
		$login = strip_tags( $login );
		$login = preg_replace( '/%([a-fA-F0-9][a-fA-F0-9])/', '', $login ) ?? '';
		$login = preg_replace( '/&.+?;/', '', $login ) ?? '';
		$login = preg_replace( '/[^a-z0-9 _.\-@]/i', '', $login ) ?? '';
		$login = trim( preg_replace( '/\s+/', ' ', $login ) ?? '' );
		if ( strlen( $login ) > static::LOGIN_MAX_LENGTH ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'user_login' => __( 'Username may not be longer than 60 characters', 'wkr' ) ) );
		}

		return $login;
	}

	/**
	 * 清洗核心列中的别名、主页与显示名，供创建与更新共用。
	 * 邮箱归一化与判重留在 UserService::validateEmail()，避免清洗器承担业务唯一性裁决。
	 *
	 * @param array<string, mixed> $userData 已收集的 users 核心列行字典，仅处理本方法列出的三列
	 * @return array<string, mixed> 供 UserService 直接写库的行字典，未传入的列保持原样
	 */
	public static function sanitizeCoreColumns( array $userData ): array {
		if ( array_key_exists( 'user_nicename', $userData ) ) {
			$userData['user_nicename'] = static::sanitizeNicename( (string) $userData['user_nicename'] );
		}
		if ( array_key_exists( 'user_url', $userData ) ) {
			$userData['user_url'] = static::sanitizeUrl( (string) $userData['user_url'] );
		}
		if ( array_key_exists( 'display_name', $userData ) ) {
			$userData['display_name'] = static::sanitizeDisplayName( (string) $userData['display_name'] );
		}

		return $userData;
	}

	/**
	 * 清洗 URL 别名：转小写、空白与连续连字符归一，仅保留 URL-safe 字符（含下划线，对齐 WordPress），限 50 字符。
	 *
	 * @param string $nicename 显式传入或由登录名派生的别名，清洗后作为 URL 中的用户标识
	 * @return string 供 users.user_nicename 落库的值，为空或超过列宽抛 422
	 */
	private static function sanitizeNicename( string $nicename ): string {
		$nicename = strtolower( strip_tags( $nicename ) );
		$nicename = preg_replace( '/&.+?;/', '', $nicename ) ?? '';
		$nicename = preg_replace( '/[\s\-]+/', '-', $nicename ) ?? '';
		$nicename = preg_replace( '/[^a-z0-9\-_]/', '', $nicename ) ?? '';
		$nicename = trim( $nicename, '-_' );
		if ( $nicename === '' || strlen( $nicename ) > static::NICENAME_MAX_LENGTH ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'user_nicename' => __( 'Invalid user nicename', 'wkr' ) ) );
		}

		return $nicename;
	}

	/**
	 * 清洗个人主页：空值放行，非空必须为 http(s)（阻断 javascript: 等可执行协议）且不超过 100 字符。
	 *
	 * @param string $url 表单提交的个人主页地址，空值表示清空主页
	 * @return string 供 users.user_url 落库的地址，协议非法或超过列宽抛 422
	 */
	private static function sanitizeUrl( string $url ): string {
		if ( $url === '' ) {
			return '';
		}
		$valid = filter_var( $url, FILTER_VALIDATE_URL ) !== false;
		if ( $valid ) {
			$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
			$valid  = $scheme === 'http' || $scheme === 'https';
		}
		if ( ! $valid || strlen( $url ) > static::URL_MAX_LENGTH ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'user_url' => __( 'Invalid user URL', 'wkr' ) ) );
		}

		return $url;
	}

	/**
	 * 校验显示名不超过列宽 250 个字符，中文按字符而非字节计。
	 *
	 * @param string $name 表单提交的显示名，按字符计数避免中文按字节误拒
	 * @return string 供 users.display_name 落库的文本，超长抛 422
	 */
	private static function sanitizeDisplayName( string $name ): string {
		if ( static::characterLength( $name ) > static::DISPLAY_NAME_MAX_LENGTH ) {
			throw new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( 'display_name' => __( 'Display name may not be longer than 250 characters', 'wkr' ) ) );
		}

		return $name;
	}

	/**
	 * 计算 UTF-8 字符数：不依赖 mbstring，以便独立运行时与测试口径一致。
	 *
	 * @param string $value 待计数文本，用于显示名列宽与密码下限的字符数校验
	 * @return int 供调用方与字符数上限或下限比较
	 */
	public static function characterLength( string $value ): int {
		return (int) preg_match_all( '/./us', $value );
	}
}
