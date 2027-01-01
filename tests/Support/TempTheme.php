<?php
declare( strict_types=1 );

/**
 * 测试临时主题目录的统一命名：全部落在 themes/_wkr_test_* 下，由 .gitignore 忽略。
 * 主题名须为单层目录名，且 ContentSchema 按主题名缓存声明，故各用例仍保留独立名字。
 */

/** 临时主题目录的固定前缀。 */
const WKR_TEST_THEME_PREFIX = '_wkr_test_';

/**
 * 把用例标识转成合法且互不冲突的临时主题名。
 * @param string $name 用例标识
 * @return string 供 WKR_THEME 与 themes/ 目录共用的主题名
 */
function wkrTestThemeName( string $name ): string {
	return WKR_TEST_THEME_PREFIX . preg_replace( '/[^A-Za-z0-9_-]/', '_', $name );
}

/**
 * 临时主题目录的绝对路径。
 * @param string $name 用例标识
 * @return string themes/_wkr_test_{$name} 的绝对路径
 */
function wkrTestThemeRoot( string $name ): string {
	return WKR_ROOT . '/themes/' . wkrTestThemeName( $name );
}
