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
