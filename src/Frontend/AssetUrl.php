<?php
declare( strict_types=1 );

namespace App\Frontend;

use App\SiteOptions;

/**
 * 站内静态资源 URL 解析：以 SiteUrl 为基准，启用 CDN 时统一改写静态资源入口。
 *
 * 不在整页 HTML 上做正则替换，只在服务端资源入口与前端动态加载两处生成 URL，
 * 避免 worker 常驻下的输出缓冲风险。CDN 配置按请求缓存，由 RequestState::reset() 复位。
 */
final class AssetUrl {
	/** @var ?array{enabled: bool, url: string} */
	private static ?array $cdnConfig = null;

	/**
	 * 解析站内静态资源路径：补站点根网址，启用 CDN 时替换为 CDN 节点。
	 *
	 * @param string $path 形如 /assets/... 的站内路径
	 * @return string 可直接放进 href/src 的资源 URL
	 */
	public static function resolveUrl( string $path ): string {
		if ( ! str_starts_with( $path, '/' ) ) {
			$path = '/' . $path;
		}

		$base = SiteUrl::homeUrl();
		$cdn  = static::cdnConfig();

		if ( $base === '' || ! $cdn['enabled'] || $cdn['url'] === '' ) {
			return $base . $path;
		}

		return $cdn['url'] . $path;
	}

	/**
	 * 返回下发给前端的 CDN 规则，与服务端解析共用同一份配置。
	 * @return array{enabled: bool, url: string} CDN 规则
	 */
	public static function clientConfig(): array {
		return static::cdnConfig();
	}

	/**
	 * 复位请求内 CDN 配置缓存。
	 * @return void 无返回值
	 */
	public static function reset(): void {
		static::$cdnConfig = null;
	}

	/**
	 * 按请求加载一次 CDN 配置；安装期应用未装配时不读站点配置。
	 * @return array{enabled: bool, url: string} CDN 规则
	 */
	private static function cdnConfig(): array {
		if ( static::$cdnConfig !== null ) {
			return static::$cdnConfig;
		}

		if ( ! SiteUrl::isConfigured() ) {
			return static::defaultCdnConfig();
		}

		$cdnUrl = SiteOptions::getCdnUrl();

		static::$cdnConfig = array(
			'enabled' => SiteOptions::isCdnEnabled() && $cdnUrl !== '',
			'url'     => $cdnUrl,
		);

		return static::$cdnConfig;
	}

	/**
	 * 无数据库连接时的默认 CDN 规则。
	 * @return array{enabled: bool, url: string} 默认 CDN 规则
	 */
	private static function defaultCdnConfig(): array {
		return array(
			'enabled' => false,
			'url'     => '',
		);
	}
}
