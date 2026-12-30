<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Config;
use App\DB\Database;
use App\Frontend\AssetUrl;
use App\Frontend\PageRouter;
use App\Frontend\SiteUrl;
use App\SiteOptions;

/**
 * 站点根网址与静态资源 CDN 解析回归：配置优先、域名推导、scheme 参数与安装期回落。
 */

test( 'home_url 优先使用配置根网址，未配置时按请求域名推导', static function (): void {
	$savedHost  = $_SERVER['HTTP_HOST'] ?? null;
	$savedHttps = $_SERVER['HTTPS'] ?? null;

	try {
		SiteUrl::reset();
		AssetUrl::reset();
		unset( $_SERVER['HTTP_HOST'], $_SERVER['HTTPS'] );
		assertSame( '', home_url() );
		assertSame( '/assets/wkr.js', home_url( 'assets/wkr.js' ) );

		$_SERVER['HTTP_HOST'] = 'blog.example.com';
		assertSame( 'http://blog.example.com', home_url() );
		assertSame( 'http://blog.example.com/assets/wkr.js', home_url( '/assets/wkr.js' ) );

		$_SERVER['HTTPS'] = 'on';
		assertSame( 'https://blog.example.com', home_url() );

		SiteUrl::configure( 'https://primary.example.com/' );
		assertSame( 'https://primary.example.com', home_url() );
		assertSame( 'https://primary.example.com/dashboard', home_url( '/dashboard' ) );
	} finally {
		SiteUrl::reset();
		AssetUrl::reset();
		if ( $savedHost === null ) {
			unset( $_SERVER['HTTP_HOST'] );
		} else {
			$_SERVER['HTTP_HOST'] = $savedHost;
		}
		if ( $savedHttps === null ) {
			unset( $_SERVER['HTTPS'] );
		} else {
			$_SERVER['HTTPS'] = $savedHttps;
		}
	}
} );

test( 'home_url 的 scheme 参数对齐 WordPress', static function (): void {
	$savedHttps = $_SERVER['HTTPS'] ?? null;

	try {
		unset( $_SERVER['HTTPS'] );
		SiteUrl::configure( 'https://site.example.com/blog' );
		assertSame( 'https://site.example.com/blog/assets/a.css', home_url( '/assets/a.css' ) );
		assertSame( 'http://site.example.com/blog/assets/a.css', home_url( '/assets/a.css', 'http' ) );
		assertSame( 'https://site.example.com/blog/assets/a.css', home_url( '/assets/a.css', 'https' ) );
		assertSame( '/blog/assets/a.css', home_url( '/assets/a.css', 'relative' ) );
		assertSame( '/blog', home_url( '', 'relative' ) );
		assertSame( 'https://site.example.com/blog/assets/a.css', home_url( '/assets/a.css', 'rest' ) );

		SiteUrl::configure( 'http://site.example.com/blog' );
		$_SERVER['HTTPS'] = 'on';
		assertSame( 'https://site.example.com/blog/assets/a.css', home_url( '/assets/a.css' ) );
		assertSame( 'http://site.example.com/blog/assets/a.css', home_url( '/assets/a.css', 'http' ) );

		SiteUrl::configure( '//site.example.com' );
		assertSame( 'https://site.example.com/assets/a.css', home_url( '/assets/a.css' ) );
	} finally {
		SiteUrl::reset();
		AssetUrl::reset();
		if ( $savedHttps === null ) {
			unset( $_SERVER['HTTPS'] );
		} else {
			$_SERVER['HTTPS'] = $savedHttps;
		}
	}
} );

test( 'wkr_asset 启用 CDN 后统一改写静态资源', static function (): void {
	SiteUrl::reset();
	AssetUrl::reset();
	SiteUrl::configure( 'https://site.example.com' );
	SiteOptions::assign( array(
		'enable_cdn' => 1,
		'cdn_url'    => 'https://cdn.example.com/',
	) );

	try {
		assertTrue( str_starts_with( wkr_asset( '/assets/css/bulma.min.css' ), 'https://cdn.example.com/assets/css/bulma.min.css?v=' ) );
		assertTrue( str_starts_with( wkr_asset( '/dashboard/dashboard.js' ), 'https://cdn.example.com/dashboard/dashboard.js?v=' ) );
		assertTrue( str_starts_with( wkr_asset( '/settings/settings.css' ), 'https://cdn.example.com/settings/settings.css?v=' ) );
		assertSame( array(
			'enabled' => true,
			'url'     => 'https://cdn.example.com',
		), AssetUrl::clientConfig() );
	} finally {
		SiteUrl::reset();
		SiteOptions::reset();
		AssetUrl::reset();
	}
} );

test( 'CDN 禁用或节点非法时静态资源保持根网址', static function (): void {
	SiteUrl::reset();
	AssetUrl::reset();
	SiteUrl::configure( 'https://site.example.com' );
	SiteOptions::assign( array(
		'enable_cdn' => 1,
		'cdn_url'    => 'javascript:alert(1)',
	) );

	try {
		assertTrue( str_starts_with( wkr_asset( '/assets/wkr.js' ), 'https://site.example.com/assets/wkr.js?v=' ) );
		assertFalse( AssetUrl::clientConfig()['enabled'] );
	} finally {
		SiteUrl::reset();
		SiteOptions::reset();
		AssetUrl::reset();
	}
} );

test( '启用 CDN 后主题静态资源走 CDN 节点', static function (): void {
	SiteUrl::reset();
	AssetUrl::reset();
	SiteUrl::configure( 'https://site.example.com' );
	SiteOptions::assign( array(
		'enable_cdn' => 1,
		'cdn_url'    => 'https://cdn.example.com',
	) );

	try {
		assertTrue( str_starts_with( wkr_asset( '/themes/default/style.css' ), 'https://cdn.example.com/themes/default/style.css?v=' ) );

		$front = headOutput( array( 'route' => array( 'type' => 'home' ), 'theme' => 'default' ) );
		assertTrue( str_contains( $front, 'href="https://cdn.example.com/themes/default/style.css?v=' ) );
	} finally {
		SiteUrl::reset();
		SiteOptions::reset();
		AssetUrl::reset();
	}
} );

test( '安装期未装配应用时不读取 CDN 配置', static function (): void {
	SiteUrl::reset();
	AssetUrl::reset();
	SiteOptions::assign( array(
		'enable_cdn' => 1,
		'cdn_url'    => 'https://cdn.example.com',
	) );

	try {
		assertSame( array(
			'enabled' => false,
			'url'     => '',
		), AssetUrl::clientConfig() );
		assertTrue( str_starts_with( wkr_asset( '/assets/css/bulma.min.css' ), '/assets/css/bulma.min.css?v=' ) );
	} finally {
		SiteUrl::reset();
		SiteOptions::reset();
		AssetUrl::reset();
	}
} );

test( '子目录部署下前端链接与全局数据统一以 home_url 为基准', static function (): void {
	$savedTheme = $_SERVER['WKR_THEME'] ?? null;
	$savedUri   = $_SERVER['REQUEST_URI'] ?? null;

	$_SERVER['WKR_THEME'] = 'default';
	SiteUrl::reset();
	AssetUrl::reset();
	SiteUrl::configure( 'https://site.example.com/blog' );

	$values = fixtureConfig();
	$values['db']['type'] = 'sqlite';
	$values['db']['database'] = ':memory:';
	$database = new Database( Config::fromArray( $values ) );
	$GLOBALS['wpdb'] = $database->wpdb();
	$database->connection()->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );

	try {
		assertSame( 'https://site.example.com/blog/post/12', wkr_get_permalink( array( 'post_type' => 'post', 'ID' => 12 ) ) );
		assertSame( 'https://site.example.com/blog/post/12', wkr_get_post_preview_url( array( 'post_type' => 'post', 'ID' => 12, 'post_status' => 'publish' ) ) );
		assertSame( 'https://site.example.com/blog/post/12?preview=true', wkr_get_post_preview_url( array( 'post_type' => 'post', 'ID' => 12, 'post_status' => 'pending' ) ) );
		assertSame( 'https://site.example.com/blog/dashboard?module=post/post-form&post_id=12', wkr_get_post_edit_url( 12 ) );
		assertSame( 'https://site.example.com/blog/category/news', wkr_get_term_link( array( 'taxonomy' => 'category', 'slug' => 'news' ) ) );

		$_SERVER['REQUEST_URI'] = '/blog/category/news?paged=1&lang=en_US';
		assertSame( 'https://site.example.com/blog/category/news?paged=2&lang=en_US', wkr_get_paged_url( 2 ) );

		$head = headOutput();
		assertTrue( str_contains( $head, '"homeUrl":"https://site.example.com/blog"' ) );
		assertTrue( str_contains( $head, '"apiBase":"https://site.example.com/blog/api"' ) );
		assertTrue( str_contains( $head, '"moduleApi":"https://site.example.com/blog/api/module"' ) );
		assertTrue( str_contains( $head, '"queryApi":"https://site.example.com/blog/api/query"' ) );
		assertTrue( str_contains( $head, '"actionApi":"https://site.example.com/blog/api/action"' ) );
		assertTrue( str_contains( $head, '"adminPath":"https://site.example.com/blog/dashboard"' ) );
		assertTrue( str_contains( $head, '"settingsPath":"https://site.example.com/blog/settings"' ) );

		frontendIdentity( array( 'administrator' ) );
		$admin    = frontendBody( PageRouter::ADMIN_PATH );
		$settings = frontendBody( PageRouter::SETTINGS_PATH, 'default', true, array( 'group' => 'email' ) );
		$home     = frontendBody( '/' );

		assertTrue( str_contains( $admin, 'href="https://site.example.com/blog/settings"' ) );
		assertTrue( str_contains( $admin, '"base":"https://site.example.com/blog/dashboard"' ) );
		assertTrue( str_contains( $settings, 'href="https://site.example.com/blog/dashboard"' ) );
		assertTrue( str_contains( $settings, 'href="https://site.example.com/blog/settings?group=email"' ) );
		assertTrue( str_contains( $settings, '"dashboardPath":"https://site.example.com/blog/dashboard"' ) );
		assertTrue( str_contains( $home, 'href="https://site.example.com/blog"' ) );
	} finally {
		Auth::clearCurrentUser();
		SiteUrl::reset();
		AssetUrl::reset();
		if ( $savedTheme === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $savedTheme;
		}
		if ( $savedUri === null ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $savedUri;
		}
	}
} );
