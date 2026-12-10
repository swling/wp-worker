<?php
declare( strict_types=1 );

/**
 * 装配冒烟测试：源码级类引用完整性。
 *
 * Application::handle() 的装配路径（含各 use 依赖）没有端到端用例，坏 import
 * 不会在回归里暴露，只会在真实请求时 fatal。这里静态扫描全部 src 文件：
 * 1. 每个 use 引用的 App 类必须存在（autoload 可解析）；
 * 2. 每个导入的别名必须在文件体内被使用（不允许死 import）。
 * 两者都不依赖运行请求，改动任何源码后跑回归即可拦截同类问题。
 */

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/src', FilesystemIterator::SKIP_DOTS )
);
$srcFiles = array();
foreach ( $iterator as $file ) {
	if ( $file->isFile() && $file->getExtension() === 'php' ) {
		$srcFiles[] = $file->getPathname();
	}
}
sort( $srcFiles );

test( '装配冒烟：src 全部文件的 use 类引用可解析且无死 import', function () use ( $srcFiles ): void {
	assertTrue( $srcFiles !== array(), '应至少扫描到 src 下的源码文件' );

	foreach ( $srcFiles as $file ) {
		$code     = file_get_contents( $file );
		$relative = substr( $file, strrpos( $file, 'src/' ) );

		// 去掉字符串字面量（先于注释，避免 URL 里的 // 被误当行注释）与注释，
		// 避免把示例文本误当成引用。
		$code = preg_replace( '/\'(?:[^\'\\\\]|\\\\.)*\'/s', "''", $code );
		$code = preg_replace( '/"(?:[^"\\\\]|\\\\.)*"/s', '""', $code );
		$code = preg_replace( '/\/\*.*?\*\//s', '', $code );
		$code = preg_replace( '/\/\/[^\n]*/', '', $code );

		// 收集 use App\... 导入：别名 => 完整类名（use function / use const 无类目标，天然不匹配）。
		$imports = array();
		preg_match_all( '/^use\s+(App\\\\[\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m', $code, $matches, PREG_SET_ORDER );
		foreach ( $matches as $m ) {
			$target = $m[1];
			$alias  = ( $m[2] ?? '' ) !== '' ? $m[2] : substr( $target, (int) strrpos( $target, '\\' ) + 1 );
			$imports[ $alias ] = $target;
		}

		// 文件体内（use 行之外）的引用，用于死 import 判定。
		$body = preg_replace( '/^use\s+[^;]+;\s*$/m', '', $code );

		foreach ( $imports as $alias => $target ) {
			assertTrue(
				class_exists( $target ) || interface_exists( $target ) || trait_exists( $target ),
				"{$relative} 引用的 {$target} 无法解析"
			);
			assertTrue(
				preg_match( '/\b' . preg_quote( $alias, '/' ) . '\b/', $body ) === 1,
				"{$relative} 导入的 {$alias} 未被使用（死 import）"
			);
		}
	}
} );
