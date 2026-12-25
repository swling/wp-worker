<?php
declare( strict_types=1 );

namespace App\Frontend;

/**
 * 站点根网址：前端所有 URL 的统一基准，对齐 WordPress 的 home_url()。
 *
 * 详情、分类、分页、面板、设置页与静态资源的 URL 都以这里为锚点；
 * 由 Application 每请求按 config.php 的 app.home_url 注入，RequestState::reset() 复位。
 * 未配置时按当前请求的 HTTP_HOST 与协议推导，CLI 无域名时返回空串（URL 维持相对路径）。
 */
final class SiteUrl {
	/** @var ?string 当前请求配置的根网址；null 表示应用尚未装配（如安装期） */
	private static ?string $homeUrl = null;

	/**
	 * 注入当前请求的根网址并标记应用已装配。
	 *
	 * @param string $homeUrl config.php 中的 app.home_url，未配置时为空串
	 * @return void 无返回值
	 */
	public static function configure( string $homeUrl ): void {
		static::$homeUrl = $homeUrl;
	}

	/**
	 * 应用是否已装配（根网址已注入）。
	 * @return bool 已装配返回 true
	 */
	public static function isConfigured(): bool {
		return static::$homeUrl !== null;
	}

	/**
	 * 取站点根网址，可按需拼接站内路径并指定协议。
	 *
	 * $scheme 对齐 WordPress：只认 http / https / relative，其余值（含 null、rest 等）
	 * 在 SSL 请求下取 https，否则沿用配置根网址的协议；relative 只返回路径部分。
	 *
	 * @param string $path 可选的站内路径
	 * @param ?string $scheme 目标协议，默认 null
	 * @return string 根网址（无结尾斜杠），带 path 时拼在后面
	 */
	public static function homeUrl( string $path = '', ?string $scheme = null ): string {
		$base = static::$homeUrl !== null ? trim( static::$homeUrl ) : '';

		if ( $base === '' ) {
			$host = isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ? trim( $_SERVER['HTTP_HOST'] ) : '';
			if ( $host !== '' ) {
				$base = static::requestScheme() . '://' . $host;
			}
		}

		$base = rtrim( $base, '/' );

		if ( str_starts_with( $base, '//' ) ) {
			$base = 'http:' . $base;
		}

		if ( $scheme !== 'http' && $scheme !== 'https' && $scheme !== 'relative' ) {
			$scheme = static::isSsl() ? 'https' : ( (string) parse_url( $base, PHP_URL_SCHEME ) ?: 'http' );
		}

		if ( $scheme === 'relative' ) {
			$url = (string) preg_replace( '#^\w+://[^/]*#', '', $base );
		} else {
			$url = (string) preg_replace( '#^\w+://#', $scheme . '://', $base );
		}

		if ( $path !== '' ) {
			$url .= '/' . ltrim( $path, '/' );
		}

		return $url;
	}

	/**
	 * 复位请求级根网址。
	 * @return void 无返回值
	 */
	public static function reset(): void {
		static::$homeUrl = null;
	}

	/**
	 * 当前请求是否为 HTTPS。
	 * @return bool HTTPS 请求返回 true
	 */
	private static function isSsl(): bool {
		$https = $_SERVER['HTTPS'] ?? '';

		return is_string( $https ) && $https !== '' && $https !== 'off';
	}

	/**
	 * 推导当前请求的协议。
	 * @return string http 或 https
	 */
	private static function requestScheme(): string {
		return static::isSsl() ? 'https' : 'http';
	}
}
