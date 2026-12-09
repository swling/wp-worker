<?php
declare( strict_types=1 );

namespace App\Frontend;

/**
 * 当前 worker 的主题定位。
 *
 * 主题由启动期环境变量 WKR_THEME 确定，与主题钩子的加载来源保持一致；
 * 请求期只读这个名字，不再按域名解析主题。内容类型声明由 App\Schema\ContentSchema 提供。
 */
final class Theme {
	/**
	 * 当前主题名：未设置时为 default，非法名字返回空串由调用方降级处理。
	 * @return string 主题目录名，或空串
	 */
	public static function getName(): string {
		$raw = $_SERVER['WKR_THEME'] ?? $_ENV['WKR_THEME'] ?? '';
		if ( ! is_string( $raw ) ) {
			return 'default';
		}
		if ( $raw === '' ) {
			return 'default';
		}
		if ( ! static::isValidName( $raw ) ) {
			return '';
		}

		return $raw;
	}

	/**
	 * 当前主题的根目录绝对路径。
	 * @return string themes/{主题} 的绝对路径
	 */
	public static function getRootPath(): string {
		return dirname( __DIR__, 2 ) . '/themes/' . static::getName();
	}

	/**
	 * 主题目录名的合法字符校验。
	 * @param mixed $value 待校验的值
	 * @return bool 合法返回 true，否则 false
	 */
	private static function isValidName( mixed $value ): bool {
		return is_string( $value ) && preg_match( '/^[A-Za-z0-9_-]+$/', $value ) === 1;
	}
}
