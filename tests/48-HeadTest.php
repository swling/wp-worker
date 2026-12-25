<?php
declare( strict_types=1 );

use App\Frontend\AssetUrl;
use App\Frontend\PageRouter;
use App\Frontend\SiteUrl;
use App\SiteOptions;

/**
 * head 统一处理回归：版本号、全局 JS 变量、动作钩子、公共样式、[v-cloak] 内联样式与模板接入。
 */

/**
 * 捕获一次 wkr_head() 的输出。
 *
 * @param array<string, mixed> $view 当前模板变量
 * @return string head 输出正文
 */
function headOutput( array $view = array() ): string {
	ob_start();

	try {
		wkr_head( $view );

		return (string) ob_get_clean();
	} catch ( Throwable $e ) {
		ob_end_clean();
		throw $e;
	}
}

test( 'wkr_head 只触发动作，本身不输出内容', function (): void {
	$php = (string) file_get_contents( dirname( __DIR__ ) . '/src/Function/frontend.php' );
	assertTrue( preg_match( '/function wkr_head\( array \$view = array\(\) \): void \{\s*do_action\( \'wkr_head\', \$view \);\s*\}/', $php ) === 1 );

	// 默认输出由 default-hooks.php 挂载，不写死在函数里。
	$hooks = (string) file_get_contents( dirname( __DIR__ ) . '/default-hooks.php' );
	assertTrue( str_contains( $hooks, "add_action( 'wkr_head', 'wkr_head_global_data' )" ) );
	assertTrue( str_contains( $hooks, "add_action( 'wkr_head', 'wkr_head_common_styles' )" ) );
	assertTrue( str_contains( $hooks, "add_action( 'wkr_head', 'wkr_head_inline_styles' )" ) );
	assertTrue( str_contains( $hooks, "add_action( 'wkr_head', 'wkr_head_page_assets' )" ) );
} );

test( 'wkr_head 输出版本号与全局 JS 变量', function (): void {
	$html = headOutput();

	assertTrue( str_contains( $html, 'const wkr = ' ) );
	assertTrue( str_contains( $html, '"ver":"' . WKR_VER . '"' ) );
	assertTrue( str_contains( $html, '"apiBase":"/api"' ) );
	assertTrue( str_contains( $html, '"moduleApi":"/api/module"' ) );
	assertTrue( str_contains( $html, '"queryApi":"/api/query"' ) );
	assertTrue( str_contains( $html, '"actionApi":"/api/action"' ) );
	assertTrue( str_contains( $html, '"locale":"' . wkr_locale() . '"' ) );
	$locale = wkr_locale();
	$lang   = $locale === 'zh_CN' ? 'zh_CN' : 'en';
	assertTrue( str_contains( $html, '"lang":"' . $lang . '"' ) );
	assertTrue( str_contains( $html, '"adminPath":"' . PageRouter::ADMIN_PATH . '"' ) );
	assertTrue( str_contains( $html, '"settingsPath":"' . PageRouter::SETTINGS_PATH . '"' ) );
} );

test( 'wkr_head 下发配置中的主辅配色', function (): void {
	SiteOptions::assign( array( 'primary_color' => 'Danger', 'second_color' => 'warning' ) );

	try {
		assertTrue( str_contains( headOutput(), '"color":{"primary":"danger","second":"warning"}' ) );
	} finally {
		SiteOptions::reset();
	}
} );

test( 'wkr_head 下发配置中的 CDN 规则与根网址', function (): void {
	SiteUrl::reset();
	AssetUrl::reset();
	SiteUrl::configure( 'https://site.example.com' );
	SiteOptions::assign( array(
		'enable_cdn' => 1,
		'cdn_url'    => 'https://cdn.example.com/',
	) );

	try {
		assertSame( 'https://site.example.com', home_url() );
		assertSame( 'https://site.example.com/assets/a.css', home_url( '/assets/a.css' ) );
		assertTrue( str_contains( headOutput(), '"cdn":{"enabled":true,"url":"https://cdn.example.com"}' ) );
		assertTrue( str_starts_with( wkr_asset( '/assets/css/bulma.min.css' ), 'https://cdn.example.com/assets/css/bulma.min.css?v=' ) );
	} finally {
		SiteOptions::reset();
		SiteUrl::reset();
		AssetUrl::reset();
	}
} );

test( 'wkr_head 公共样式带文件版本戳', function (): void {
	$html = headOutput();

	assertTrue( str_contains( $html, '/assets/css/bulma.min.css?v=' ) );
	assertTrue( str_contains( $html, '/assets/fontawesome/7.3.1/css/all.min.css?v=' ) );
} );

test( 'wkr_head 内联输出压缩后的 [v-cloak] 骨架屏样式', function (): void {
	$html = headOutput();
	$css  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/css/inline.min.css' );

	assertTrue( str_contains( $html, '<style id="wkr-inline-css">' . $css . '</style>' ) );
} );

test( 'wkr_head 触发动作钩子供主题追加 head 内容', function (): void {
	$called  = false;
	$callback = static function ( array $view = array() ) use ( &$called ): void {
		$called = true;
		echo '<meta name="wkr-head-test" content="1">';
	};

	add_action( 'wkr_head', $callback );
	$html = headOutput();
	remove_action( 'wkr_head', $callback );

	assertTrue( $called );
	assertTrue( str_contains( $html, '<meta name="wkr-head-test" content="1">' ) );
} );

test( '前端主题、管理面板与设置页都接入 wkr_head 且不再直挂静态资源', function (): void {
	$root = dirname( __DIR__ );
	$files = array(
		'/themes/default/header.php',
		'/dashboard/index.php',
		'/settings/index.php',
	);

	foreach ( $files as $file ) {
		$content = (string) file_get_contents( $root . $file );
		assertTrue( str_contains( $content, '<?php wkr_head( $view ); ?>' ), $file . ' 未调用 wkr_head()' );
		assertFalse( str_contains( $content, 'wkr_asset(' ), $file . ' 仍直接挂载静态资源' );
	}
} );

test( 'wkr_head 按页面类型只挂载该页面所需的静态资源，脚本统一 defer', function (): void {
	$admin = headOutput( array( 'route' => array( 'type' => 'admin' ), 'theme' => 'default' ) );
	assertTrue( str_contains( $admin, '/dashboard/dashboard.css?v=' ) );
	assertTrue( str_contains( $admin, '<script defer src="' . wkr_asset( '/assets/lib/vue.global.prod.js' ) . '"></script>' ) );
	assertTrue( str_contains( $admin, '<script defer src="' . wkr_asset( '/dashboard/dashboard.js' ) . '"></script>' ) );
	assertFalse( str_contains( $admin, '/settings/settings.css' ) );
	assertFalse( str_contains( $admin, '/themes/default/style.css' ) );

	$settings = headOutput( array( 'route' => array( 'type' => 'settings' ), 'theme' => 'default' ) );
	assertTrue( str_contains( $settings, '/settings/settings.css?v=' ) );
	assertTrue( str_contains( $settings, '<script defer src="' . wkr_asset( '/settings/settings.js' ) . '"></script>' ) );
	assertFalse( str_contains( $settings, '/dashboard/dashboard.css' ) );
	assertFalse( str_contains( $settings, '/assets/post-form.js' ) );

	$front = headOutput( array( 'route' => array( 'type' => 'home' ), 'theme' => 'default' ) );
	assertTrue( str_contains( $front, '/themes/default/style.css?v=' ) );
	assertFalse( str_contains( $front, '/dashboard/dashboard.css' ) );
	assertFalse( str_contains( $front, '/settings/settings.css' ) );
	assertFalse( str_contains( $front, '<script defer' ) );
} );

test( 'wkr_head 页面资源走统一 CDN 改写', function (): void {
	SiteUrl::reset();
	AssetUrl::reset();
	SiteUrl::configure( 'https://site.example.com' );
	SiteOptions::assign( array(
		'enable_cdn' => 1,
		'cdn_url'    => 'https://cdn.example.com',
	) );

	try {
		$admin = headOutput( array( 'route' => array( 'type' => 'admin' ) ) );
		assertTrue( str_contains( $admin, 'href="https://cdn.example.com/dashboard/dashboard.css?v=' ) );
		assertTrue( str_contains( $admin, 'src="https://cdn.example.com/assets/wkr.js?v=' ) );
	} finally {
		SiteOptions::reset();
		SiteUrl::reset();
		AssetUrl::reset();
	}
} );

test( '前端 JS 从全局 wkr 读取项目数据并给按需加载的资源加版本戳', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );

	assertTrue( str_contains( $js, 'var wkr_api_base   = wkr.apiBase;' ) );
	assertTrue( str_contains( $js, 'var wkr_module_api = wkr.moduleApi;' ) );
	assertTrue( str_contains( $js, 'function wkr_asset_url( url )' ) );
	assertTrue( str_contains( $js, 'function wkr_asset_version( url )' ) );
	assertTrue( str_contains( $js, 'const resolved = wkr_asset_url( url );' ) );
	assertTrue( str_contains( $js, "script.src = wkr_asset_version( src );" ) );
	assertTrue( str_contains( $js, 'link.href = wkr_asset_version( href );' ) );
	assertTrue( str_contains( $js, "encodeURIComponent( wkr.ver || '0' )" ) );
	assertTrue( str_contains( $js, 'app.config.globalProperties.wkr = wkr;' ) );
} );
