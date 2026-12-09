<?php
declare( strict_types=1 );

namespace App\Frontend;

use App\Config;
use App\Logging\Logger;

/**
 * 当前 worker 的主题定位与内容类型声明解析。
 *
 * 主题由启动期环境变量 WKR_THEME 确定，与主题钩子的加载来源保持一致；
 * 请求期只读这个名字，不再按域名解析主题。模板在 themes/{主题}/ 下，
 * 内容类型声明由主题 config.php 提供，解析结果按主题名缓存到 worker 结束。
 */
final class Theme {
	/** @var int 首页与分类列表的默认条数 */
	private const DEFAULT_PER_PAGE = 10;

	/** @var string 无有效首页类型声明时的回落类型 */
	private const DEFAULT_HOME_POST_TYPE = 'post';

	/** @var array<string, array<string, mixed>> 按主题名缓存的解析结果 */
	private static array $configCache = array();

	/**
	 * 当前主题名：未设置时为 default，非法名字返回空串由调用方降级处理。
	 * @return string 主题目录名，或空串
	 */
	public static function getName(): string {
		$raw = $_SERVER['WKR_THEME'] ?? $_ENV['WKR_THEME'] ?? '';
		if ( ! is_string( $raw ) ) {
			return 'default';
		}
		if ( $raw === '' ) {
			return 'default';
		}
		if ( ! static::isValidName( $raw ) ) {
			return '';
		}

		return $raw;
	}

	/**
	 * 当前主题的根目录绝对路径。
	 * @return string themes/{主题} 的绝对路径
	 */
	public static function getRootPath(): string {
		return dirname( __DIR__, 2 ) . '/themes/' . static::getName();
	}

	/**
	 * 读取主题配置文件 themes/{主题}/config.php，按主题名缓存到 worker 生命周期结束。
	 * 配置各项平铺在顶层，文件缺失或结构异常时回落到项目默认内容类型。
	 * 非法声明不改变运行行为，只在 debug 下汇总成一条警告日志。
	 *
	 * @return array{taxonomy_post_types: array<string, array<int, string>>, post_type_url_identifier: array<string, string>, post_type_url_prefix: array<string, string>, home_post_types: array<int, string>, home_per_page: int, archive_per_page: int} 主题配置
	 */
	public static function getConfig(): array {
		$theme = static::getName();
		if ( isset( static::$configCache[ $theme ] ) ) {
			return static::$configCache[ $theme ];
		}

		$warnings = array();
		$file     = static::getRootPath() . '/config.php';
		if ( $theme === '' ) {
			$warnings[] = 'invalid WKR_THEME name';
		}
		if ( ! is_file( $file ) ) {
			$warnings[] = 'config.php not found; using default content types';
			return static::storeConfig( $theme, static::makeDefaultConfig(), $warnings );
		}

		$themeConfig = require $file;
		if ( ! is_array( $themeConfig ) ) {
			$warnings[] = 'config.php did not return an array; using default content types';
			return static::storeConfig( $theme, static::makeDefaultConfig(), $warnings );
		}

		$identifiers = static::parseUrlIdentifiers( $themeConfig['post_types'] ?? array(), $warnings );
		if ( $identifiers === array() ) {
			$warnings[] = 'no valid post_type declared; using default content types';
			return static::storeConfig( $theme, static::makeDefaultConfig(), $warnings );
		}

		$taxonomyPostTypes = static::parseTaxonomyPostTypes( $themeConfig['taxonomies'] ?? array(), $identifiers, $warnings );
		$urlPrefixes       = static::parseUrlPrefixes( $themeConfig['post_types'] ?? array(), $identifiers, $warnings );
		$perPage           = static::parsePerPage( $themeConfig['per_page'] ?? array(), $warnings );

		// URL 第一段同名时 taxonomy 优先：移除该类型的前缀映射，既不可路由也不生成链接。
		foreach ( $urlPrefixes as $type => $prefix ) {
			if ( $prefix === '' ) {
				continue;
			}
			if ( ! isset( $taxonomyPostTypes[ $prefix ] ) ) {
				continue;
			}

			$warnings[] = 'URL prefix ' . $prefix . ' conflicts with taxonomy ' . $prefix . '; taxonomy wins, dropping ' . $type;
			unset( $urlPrefixes[ $type ] );
		}

		$config = array(
			'taxonomy_post_types'      => $taxonomyPostTypes,
			'post_type_url_identifier' => $identifiers,
			'post_type_url_prefix'     => $urlPrefixes,
			'home_post_types'          => static::parseHomePostTypes( $themeConfig['home_post_types'] ?? array(), $identifiers, $warnings ),
			'home_per_page'            => $perPage['home'],
			'archive_per_page'         => $perPage['archive'],
		);
		return static::storeConfig( $theme, $config, $warnings );
	}

	/**
	 * 首页取哪些文章类型。
	 * @return array<int, string> 首页文章类型列表
	 */
	public static function getHomePostTypes(): array {
		return static::getConfig()['home_post_types'];
	}

	/**
	 * 首页每页条数。
	 * @return int 首页每页条数
	 */
	public static function getHomePerPage(): int {
		return static::getConfig()['home_per_page'];
	}

	/**
	 * 分类归档每页条数。
	 * @return int 分类归档每页条数
	 */
	public static function getArchivePerPage(): int {
		return static::getConfig()['archive_per_page'];
	}

	/**
	 * 写入配置缓存并在 debug 下记录解析期警告，返回传入的配置以便调用方直接返回。
	 * @param string $theme 主题名，非法名用调用方给的标识
	 * @param array<string, mixed> $config 归一化后的配置
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, mixed> 传入的配置
	 */
	private static function storeConfig( string $theme, array $config, array $warnings ): array {
		static::$configCache[ $theme ] = $config;
		static::logWarnings( $theme, $warnings );
		return $config;
	}

	/**
	 * 项目默认内容类型：主题没有有效配置时使用。
	 * @return array{taxonomy_post_types: array<string, array<int, string>>, post_type_url_identifier: array<string, string>, post_type_url_prefix: array<string, string>, home_post_types: array<int, string>, home_per_page: int, archive_per_page: int} 默认内容类型配置
	 */
	private static function makeDefaultConfig(): array {
		return array(
			'taxonomy_post_types'      => array(
				'category' => array( 'post' ),
				'post_tag' => array( 'post' ),
			),
			'post_type_url_identifier' => array(
				'post' => 'id',
				'page' => 'post_name',
			),
			'post_type_url_prefix'     => array(
				'post' => 'post',
				'page' => '',
			),
			'home_post_types'          => array( static::DEFAULT_HOME_POST_TYPE ),
			'home_per_page'            => static::DEFAULT_PER_PAGE,
			'archive_per_page'         => static::DEFAULT_PER_PAGE,
		);
	}

	/**
	 * debug 下把解析期收集的问题合并成一条警告日志；不改变解析结果。
	 * @param string $theme 主题名，非法名用调用方给的标识
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return void 无返回值
	 */
	private static function logWarnings( string $theme, array $warnings ): void {
		if ( $warnings === array() ) {
			return;
		}
		if ( ! Config::fromFile()->debug ) {
			return;
		}

		$name = $theme !== '' ? $theme : '(invalid theme name)';
		Logger::warning(
			'Theme ' . $name . ' has ' . count( $warnings ) . ' content type config issue(s); defaults applied: '
			. implode( '; ', $warnings )
		);
	}

	/**
	 * 解析 post_types.<name>.url_identifier，只接受 id 与 post_name。
	 * @param mixed $values 主题声明的原始映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, string> 合法的类型名到标识字段的映射
	 */
	private static function parseUrlIdentifiers( mixed $values, array &$warnings ): array {
		if ( ! is_array( $values ) ) {
			$warnings[] = 'post_types is not an array';
			return array();
		}

		$identifiers = array();
		foreach ( $values as $type => $definition ) {
			if ( ! static::isValidName( $type ) ) {
				$warnings[] = 'post_types contains an invalid type name';
				continue;
			}
			if ( ! is_array( $definition ) ) {
				$warnings[] = 'post_types.' . $type . '.url_identifier is required';
				continue;
			}
			if ( ! isset( $definition['url_identifier'] ) ) {
				$warnings[] = 'post_types.' . $type . '.url_identifier is required';
				continue;
			}

			$identifier = $definition['url_identifier'];
			if ( ! in_array( $identifier, array( 'id', 'post_name' ), true ) ) {
				$warnings[] = 'post_types.' . $type . '.url_identifier must be id or post_name';
				continue;
			}

			$identifiers[ $type ] = $identifier;
		}

		return $identifiers;
	}

	/**
	 * 解析 taxonomies.<name>.post_types，只保留已声明的 post_type。
	 * @param mixed $values 主题声明的原始映射
	 * @param array<string, string> $allowedTypes 合法的 post_type 到标识字段映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, array<int, string>> taxonomy 到 post_type 列表的映射
	 */
	private static function parseTaxonomyPostTypes( mixed $values, array $allowedTypes, array &$warnings ): array {
		if ( ! is_array( $values ) ) {
			$warnings[] = 'taxonomies is not an array';
			return array();
		}

		$taxonomies = array();
		foreach ( $values as $taxonomy => $definition ) {
			if ( ! static::isValidName( $taxonomy ) ) {
				$warnings[] = 'taxonomies contains an invalid taxonomy name';
				continue;
			}
			if ( ! is_array( $definition ) ) {
				$warnings[] = 'taxonomies.' . $taxonomy . '.post_types is required and must be an array';
				continue;
			}
			if ( ! array_key_exists( 'post_types', $definition ) ) {
				$warnings[] = 'taxonomies.' . $taxonomy . '.post_types is required and must be an array';
				continue;
			}

			$taxonomies[ $taxonomy ] = static::filterTypeNames( $definition['post_types'], $allowedTypes, $warnings );
		}

		return $taxonomies;
	}

	/**
	 * 解析 post_types.<name>.url_prefix；未声明的类型用类型名，空串表示根目录页面。
	 * 根目录页面只能按 post_name 访问；重复的段名保留先声明者，舍弃后声明者。
	 *
	 * @param array<string, mixed> $values 主题声明的 post_types 原始映射
	 * @param array<string, string> $allowedTypes 合法的类型名到标识字段映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, string> 类型名到 URL 第一段的映射
	 */
	private static function parseUrlPrefixes( array $values, array $allowedTypes, array &$warnings ): array {
		$prefixes = array();
		foreach ( array_keys( $allowedTypes ) as $type ) {
			$prefixes[ $type ] = $type;
		}

		foreach ( $values as $type => $definition ) {
			if ( ! isset( $allowedTypes[ $type ] ) ) {
				$warnings[] = 'post_types contains an undeclared post_type';
				continue;
			}
			if ( ! is_array( $definition ) ) {
				continue;
			}
			if ( ! array_key_exists( 'url_prefix', $definition ) ) {
				continue;
			}

			$prefix = $definition['url_prefix'];
			if ( ! static::isValidPrefix( $prefix ) ) {
				$warnings[] = 'post_types.' . $type . '.url_prefix is not a valid URL prefix';
				continue;
			}
			if ( $prefix === '' && $allowedTypes[ $type ] !== 'post_name' ) {
				$warnings[] = 'post_types.' . $type . '.url_prefix is empty but url_identifier is not post_name; ignored';
				continue;
			}

			$prefixes[ $type ] = $prefix;
		}

		$used     = array();
		$resolved = array();
		foreach ( $prefixes as $type => $prefix ) {
			// 根目录页面不占 URL 段，多个类型可同时声明。
			if ( $prefix === '' ) {
				$resolved[ $type ] = $prefix;
				continue;
			}
			if ( isset( $used[ $prefix ] ) ) {
				$warnings[] = 'URL prefix ' . $prefix . ' is used by ' . $used[ $prefix ] . ' and ' . $type . '; first declaration wins, dropping ' . $type;
				continue;
			}

			$used[ $prefix ]    = $type;
			$resolved[ $type ] = $prefix;
		}

		return $resolved;
	}

	/**
	 * 解析首页文章类型；单个字符串按一个类型处理，非法声明按 post 处理。
	 * @param mixed $values 主题声明的原始列表
	 * @param array<string, string> $allowedTypes 合法的 post_type 到标识字段映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<int, string> 首页文章类型列表
	 */
	private static function parseHomePostTypes( mixed $values, array $allowedTypes, array &$warnings ): array {
		$names = static::filterTypeNames( $values, $allowedTypes, $warnings );
		if ( $names !== array() ) {
			return $names;
		}
		if ( $values === array() ) {
			return array( static::DEFAULT_HOME_POST_TYPE );
		}

		$warnings[] = 'home_post_types has no valid item; falling back to post';
		return array( static::DEFAULT_HOME_POST_TYPE );
	}

	/**
	 * 校验首页与分类列表的条数配置，非法值回落到默认值。
	 * @param mixed $values 主题声明的原始条数映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, int> 页面场景到条数的映射
	 */
	private static function parsePerPage( mixed $values, array &$warnings ): array {
		$limits = array(
			'home'    => static::DEFAULT_PER_PAGE,
			'archive' => static::DEFAULT_PER_PAGE,
		);
		if ( ! is_array( $values ) ) {
			$warnings[] = 'per_page is not an array';
			return $limits;
		}

		foreach ( array_keys( $limits ) as $page ) {
			if ( ! array_key_exists( $page, $values ) ) {
				continue;
			}

			$value = $values[ $page ];
			if ( ! is_int( $value ) || $value < 1 ) {
				$warnings[] = 'per_page.' . $page . ' is not a positive integer; default applied';
				continue;
			}

			$limits[ $page ] = $value;
		}

		return $limits;
	}

	/**
	 * 过滤出合法的类型名，可限定在已声明的 post_type 范围内。
	 * @param mixed $values 单个类型名或类型名列表
	 * @param array<string, string> $allowedTypes 允许的类型映射，空数组表示不限制
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<int, string> 合法的类型名列表
	 */
	private static function filterTypeNames( mixed $values, array $allowedTypes, array &$warnings ): array {
		if ( is_string( $values ) ) {
			$values = array( $values );
		}
		if ( ! is_array( $values ) ) {
			$warnings[] = 'type list is neither a string nor an array';
			return array();
		}

		$names = array();
		foreach ( $values as $value ) {
			if ( ! static::isValidName( $value ) ) {
				$warnings[] = 'type list contains an invalid type name';
				continue;
			}
			if ( $allowedTypes !== array() && ! isset( $allowedTypes[ $value ] ) ) {
				$warnings[] = 'type ' . $value . ' is not declared in post_types';
				continue;
			}

			$names[] = $value;
		}

		return $names;
	}

	/**
	 * 主题名、分类法名与类型名的合法字符校验。
	 * @param mixed $value 待校验的值
	 * @return bool 合法返回 true，否则 false
	 */
	private static function isValidName( mixed $value ): bool {
		return is_string( $value ) && preg_match( '/^[A-Za-z0-9_-]+$/', $value ) === 1;
	}

	/**
	 * URL 第一段前缀的合法字符校验，空串表示无前缀。
	 * @param mixed $value 待校验的值
	 * @return bool 合法返回 true，否则 false
	 */
	private static function isValidPrefix( mixed $value ): bool {
		return is_string( $value ) && preg_match( '/^[A-Za-z0-9_-]*$/', $value ) === 1;
	}
}
