<?php
declare( strict_types=1 );

/**
 * 启动引导：只做基础设施初始化。
 *
 * 引入第三方 Medoo，并注册 App\ 命名空间的自动加载；不读取配置，也不承载业务逻辑。
 */
define( 'WKR_ROOT', __DIR__ );

// 项目版本号：全局 JS 变量与静态资源版本戳共用，发版时统一改这里。
define( 'WKR_VER', '1.0.0' );

require_once __DIR__ . '/src/Medoo/Medoo.php';

spl_autoload_register(
	static function ( string $class ): void {
		$themePrefix = 'App\\Theme\\';
		$prefix      = 'App\\';
		$root        = 'src/';

		// 主题类走当前主题目录：去掉 App\Theme\ 后与核心类同形，只是根目录不同。
		if ( str_starts_with( $class, $themePrefix ) ) {
			$theme = \App\Frontend\Theme::getName();

			if ( $theme === '' ) {
				return;
			}

			$prefix = $themePrefix;
			$root   = 'themes/' . $theme . '/';
		}

		// 非本项目命名空间交给其它自动加载器处理。
		if ( ! str_starts_with( $class, $prefix ) ) {
			return;
		}

		// 类名即文件名：命名空间映射为目录，存在才加载。
		$relative = substr( $class, strlen( $prefix ) );
		$path     = __DIR__ . '/' . $root . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_file( $path ) ) {
			require_once $path;
		}
	}
);

// 全局函数兼容层不归 App\ 自动加载器管理，需显式引入。
require_once __DIR__ . '/src/Function/cache.php';
require_once __DIR__ . '/src/Function/frontend.php';
require_once __DIR__ . '/src/Function/hook.php';
require_once __DIR__ . '/src/Function/i18n.php';
require_once __DIR__ . '/src/Function/option.php';
require_once __DIR__ . '/src/Function/common.php';
require_once __DIR__ . '/src/Function/meta.php';
require_once __DIR__ . '/src/Function/user.php';
require_once __DIR__ . '/src/Function/permission.php';

// 外部挂载点：先加载函数层，挂载代码才能直接调用 add_filter()。
// 文件缺失时跳过，避免部署时漏带定制代码导致启动失败。
if ( is_file( __DIR__ . '/default-hooks.php' ) ) {
	require_once __DIR__ . '/default-hooks.php';
}

// 主题钩子：worker 启动时按 WKR_THEME 选定主题，整个生命周期只加载一次。
// 主题名与前端页面共用 Theme::getName()，避免两处解析规则不一致。
// 非法名字返回空串并跳过；文件缺失也跳过，纯模板主题可以不带钩子。
$theme = \App\Frontend\Theme::getName();
$file  = $theme !== '' ? __DIR__ . '/themes/' . $theme . '/hooks.php' : '';

if ( is_file( $file ) ) {
	require_once $file;
}
