<?php
declare( strict_types=1 );

/**
 * 项目统一翻译入口，前台主题与后台面板共用。
 *
 * 调用形式与 WP 一致：__( 原文, 域 ) / _e() / esc_html__() / esc_html_e() / _n()。
 * 代码里的原文统一用英文，译文在 PHP 渲染阶段写入 HTML，浏览器端不做翻译。
 * 词表按目标语言命名：后台核心域放 languages/{locale}.php，前台主题用自己的
 * 主题名作域放 themes/{主题}/languages/{locale}.php，返回「英文原文 => 该语言译文」映射。
 * 英文是原文语言，不需要 en_US 词表；中文译文在 zh_CN 词表，未收录的原文原样返回。
 * 语言来源依次为 GET lang、cookie wkr_lang、Accept-Language 首选、默认 zh_CN；
 * wkr_locale filter 最后覆盖。
 */

/**
 * @return array<int, string> 可用语言标识
 */
function wkr_locales(): array {
	$locales = (array) apply_filters( 'wkr_locales', array( 'zh_CN', 'en_US' ) );

	return array_values( array_filter( $locales, 'is_string' ) );
}

/**
 * @param string $value 语言标识
 * @param array<int, string> $locales 可用语言
 * @return string 命中的语言，未命中返回空串
 */
function wkr_exact_locale( string $value, array $locales ): string {
	$value = str_replace( '-', '_', trim( $value ) );

	foreach ( $locales as $locale ) {
		if ( strcasecmp( $value, $locale ) === 0 ) {
			return $locale;
		}
	}

	if ( strcasecmp( $value, 'en' ) !== 0 ) {
		return '';
	}

	foreach ( $locales as $locale ) {
		if ( strtolower( explode( '_', $locale )[0] ) === 'en' ) {
			return $locale;
		}
	}

	return '';
}

/**
 * @param string $header Accept-Language 请求头
 * @param array<int, string> $locales 可用语言
 * @return string 命中的语言，未命中返回空串
 */
function wkr_browser_match( string $header, array $locales ): string {
	$parts = explode( ',', $header );
	$first = trim( explode( ';', $parts[0] )[0] );
	$first = str_replace( '-', '_', strtolower( $first ) );

	foreach ( $locales as $locale ) {
		if ( strtolower( $locale ) === $first ) {
			return $locale;
		}
	}

	$prefix = explode( '_', $first )[0];

	foreach ( $locales as $locale ) {
		if ( strtolower( explode( '_', $locale )[0] ) === $prefix ) {
			return $locale;
		}
	}

	return '';
}

/**
 * @return string 请求解析出的语言，未命中时返回空串
 */
function wkr_locale_from_request(): string {
	$locales = wkr_locales();
	$get     = $_GET['lang'] ?? '';

	if ( is_string( $get ) && $get !== '' ) {
		$locale = wkr_exact_locale( $get, $locales );

		if ( $locale !== '' ) {
			return $locale;
		}
	}

	$cookie = $_COOKIE['wkr_lang'] ?? '';

	if ( is_string( $cookie ) && $cookie !== '' ) {
		$locale = wkr_exact_locale( $cookie, $locales );

		if ( $locale !== '' ) {
			return $locale;
		}
	}

	$header = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '';

	if ( is_string( $header ) && $header !== '' ) {
		$locale = wkr_browser_match( $header, $locales );

		if ( $locale !== '' ) {
			return $locale;
		}
	}

	return '';
}

/**
 * @return array<string, string> 请求级语言缓存，按引用返回供读取与重置共用
 */
function &wkr_locale_cache(): array {
	static $cache = array( 'locale' => '' );

	return $cache;
}

/**
 * 当前语言在一次请求内只解析一次，后续调用复用结果。
 * filter 在首次解析时生效；worker 每请求开头由 Application 重置。
 *
 * @return string 当前语言标识
 */
function wkr_locale(): string {
	$cache = &wkr_locale_cache();

	if ( $cache['locale'] !== '' ) {
		return $cache['locale'];
	}

	$locale = wkr_locale_from_request();

	if ( $locale === '' ) {
		$locale = 'zh_CN';
	}

	$locale = (string) apply_filters( 'wkr_locale', $locale );

	if ( preg_match( '/^[a-zA-Z0-9_-]+$/', $locale ) !== 1 ) {
		$locale = 'zh_CN';
	}

	$cache['locale'] = $locale;

	return $locale;
}

/**
 * 清空请求级语言缓存，供 worker 下一请求与测试切换语言前调用。
 * @return void
 */
function wkr_locale_reset(): void {
	$cache           = &wkr_locale_cache();
	$cache['locale'] = '';
}

/**
 * @param string $file 词表文件路径
 * @return array<string, string> 原文到译文的映射，文件不存在或格式非法时返回空数组
 */
function wkr_read_strings( string $file ): array {
	if ( ! is_file( $file ) ) {
		return array();
	}

	$strings = require $file;

	return is_array( $strings ) ? array_filter( $strings, 'is_string' ) : array();
}

/**
 * @param string $domain 词表域，wkr 为核心域读 languages/{locale}.php，其余为主题域
 * @return array<string, string> 当前语言的原文到译文映射
 */
function wkr_strings( string $domain = 'default' ): array {
	if ( preg_match( '/^[a-zA-Z0-9_-]+$/', $domain ) !== 1 ) {
		return array();
	}

	$locale = wkr_locale();
	$key    = $locale . '|' . $domain;
	static $cache = array();

	if ( isset( $cache[ $key ] ) ) {
		return $cache[ $key ];
	}

	$root  = dirname( __DIR__, 2 );
	$file  = $domain === 'wkr'
		? $root . '/languages/' . $locale . '.php'
		: $root . '/themes/' . $domain . '/languages/' . $locale . '.php';
	$cache[ $key ] = wkr_read_strings( $file );

	return $cache[ $key ];
}

/**
 * @param string $text 原文
 * @param string $domain 词表域
 * @return string 译文，未收录时返回原文
 */
function __( string $text, string $domain = 'default' ): string {
	$strings = wkr_strings( $domain );

	return $strings[ $text ] ?? $text;
}

/**
 * @param int $number 数量
 * @param int $count 译文提供的形式数
 * @return int 形式下标
 */
function wkr_plural_index( int $number, int $count ): int {
	if ( $count <= 1 ) {
		return 0;
	}

	$locale = wkr_locale();
	$index  = str_starts_with( $locale, 'zh' ) ? 0 : ( $number === 1 ? 0 : 1 );
	$index  = (int) apply_filters( 'wkr_plural_index', $index, $number, $count, $locale );

	return min( max( $index, 0 ), $count - 1 );
}

/**
 * 复数译文。词表键为「单数\0复数」，值为用 | 分隔的复数形式。
 *
 * @param string $single 单数原文
 * @param string $plural 复数原文
 * @param int $number 用于选择形式的数量
 * @param string $domain 词表域
 * @return string 对应形式的译文，未收录时返回原文对应形式
 */
function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
	$strings = wkr_strings( $domain );
	$value   = $strings[ $single . "\0" . $plural ] ?? '';

	if ( $value === '' ) {
		return $number === 1 ? $single : $plural;
	}

	$forms = explode( '|', $value );

	return $forms[ wkr_plural_index( $number, count( $forms ) ) ];
}

/**
 * @param string $text 原文
 * @param string $domain 词表域
 * @return void
 */
function _e( string $text, string $domain = 'default' ): void {
	echo __( $text, $domain );
}

/**
 * @param string $text 原文
 * @param string $domain 词表域
 * @return string 经过 HTML 转义的译文
 */
function esc_html__( string $text, string $domain = 'default' ): string {
	return htmlspecialchars( __( $text, $domain ), ENT_QUOTES, 'UTF-8' );
}

/**
 * @param string $text 原文
 * @param string $domain 词表域
 * @return void
 */
function esc_html_e( string $text, string $domain = 'default' ): void {
	echo esc_html__( $text, $domain );
}

/**
 * @param string $text 原文
 * @param string $domain 词表域
 * @return string 经过属性转义的译文
 */
function esc_attr__( string $text, string $domain = 'default' ): string {
	return htmlspecialchars( __( $text, $domain ), ENT_QUOTES, 'UTF-8' );
}

/**
 * HTML 转义：对齐 WP 原生同名函数，供模块与页面模板直接拼 HTML 使用。
 * 不翻译，只转义。原文已是译文时优先用 esc_html__。
 *
 * @param string $text 待转义文本
 * @return string 转义后的文本
 */
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * 属性值转义：与 esc_html 同形，保留独立入口便于以后按属性上下文调整。
 * @param string $text 待转义文本
 * @return string 转义后的文本
 */
function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * URL 转义：最小实现按 HTML 属性上下文转义，够本项目内部拼接链接用。
 * @param string $url 待转义 URL
 * @return string 转义后的 URL
 */
function esc_url( string $url ): string {
	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}
