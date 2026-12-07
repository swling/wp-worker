<?php
declare( strict_types=1 );

/**
 * 启动引导：只做基础设施初始化。
 *
 * 引入第三方 Medoo，并注册 App\ 命名空间的自动加载；不读取配置，也不承载业务逻辑。
 */
require_once __DIR__ . '/src/Medoo/Medoo.php';

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'App\\';

		// 非本项目命名空间交给其它自动加载器处理。
		if ( ! str_starts_with( $class, $prefix ) ) {
			return;
		}

		// 类名按命名空间映射为 src/ 下的文件路径，存在才加载。
		$relative = substr( $class, strlen( $prefix ) );
		$path     = __DIR__ . '/src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_file( $path ) ) {
			require_once $path;
		}
	}
);

// 全局函数兼容层不归 App\ 自动加载器管理，需显式引入。
require_once __DIR__ . '/src/Function/cache.php';
require_once __DIR__ . '/src/Function/hook.php';
require_once __DIR__ . '/src/Function/meta.php';

// 外部挂载点：先加载函数层，挂载代码才能直接调用 add_filter()。
// 文件缺失时跳过，避免部署时漏带定制代码导致启动失败。
if ( is_file( __DIR__ . '/default-hooks.php' ) ) {
	require_once __DIR__ . '/default-hooks.php';
}

// 主题钩子：worker 启动时按 WPAPI_THEME 选定主题，整个生命周期只加载一次。
// 同一 worker 池内的域名共用一个主题；域名间的数据库等差异仍由 config.php 按 HTTP_HOST 区分。
// 名字用正则约束，防止拼进路径穿越目录；文件缺失跳过，纯模板主题可以不带钩子。
$theme = (string) ( $_SERVER['WPAPI_THEME'] ?? 'default' );
$valid = preg_match( '/^[A-Za-z0-9_-]+$/', $theme ) === 1;
$file  = $valid ? __DIR__ . '/themes/' . $theme . '/hooks.php' : '';

if ( is_file( $file ) ) {
	require_once $file;
}
