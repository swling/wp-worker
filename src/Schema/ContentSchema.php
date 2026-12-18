<?php
declare( strict_types=1 );

namespace App\Schema;

use App\Config;
use App\Frontend\Theme;
use App\Logging\Logger;

/**
 * 项目的内容模型声明：内置 post / page 与 category / post_tag 是项目基础，主题 config.php 在其上覆盖与拓展。
 *
 * 主题声明优先且保留书写顺序，内置条目补齐未声明的类型；解析结果按主题名缓存到 worker 结束。
 * 本类只产出声明数组，URL 形态判断留给 Permalink，不查数据库。
 */
final class ContentSchema {
	/** @var int 首页与分类列表的默认条数 */
	private const DEFAULT_PER_PAGE = 10;

	/** @var string 内置首页类型，也是首页声明非法时的回落类型 */
	private const DEFAULT_HOME_POST_TYPE = 'post';

	/** @var array<string, array<string, mixed>> 按主题名缓存的解析结果 */
	private static array $configCache = array();

	/**
	 * 取解析后的内容模型配置。
	 * @return array{taxonomy_post_types: array<string, array<int, string>>, taxonomy_definitions: array<string, array<string, mixed>>, post_type_url_identifier: array<string, string>, post_type_url_prefix: array<string, string>, post_type_definitions: array<string, array<string, mixed>>, home_post_types: array<int, string>, home_per_page: int, archive_per_page: int} 配置
	 */
	public static function getConfig(): array {
		$theme = Theme::getName();
		if ( isset( static::$configCache[ $theme ] ) ) {
			return static::$configCache[ $theme ];
		}

		$warnings = array();
		$file     = Theme::getRootPath() . '/config.php';
		if ( $theme === '' ) {
			$warnings[] = 'invalid WKR_THEME name';
		}

		$themeConfig = array();
		if ( is_file( $file ) ) {
			$themeConfig = require $file;
		} else {
			$warnings[] = 'config.php not found; using built-in content types';
		}

		$merged      = static::mergeConfig( $themeConfig, $warnings );
		$identifiers       = static::parseUrlIdentifiers( $merged['post_types'], $warnings );
		$taxonomies        = static::parseTaxonomyPostTypes( $merged['taxonomies'], $identifiers, $warnings );
		$taxonomyDefs      = static::parseTaxonomyDefinitions( $merged['taxonomies'], $taxonomies, $warnings );
		$prefixes          = static::parseUrlPrefixes( $merged['post_types'], $identifiers, $warnings );
		$definitions       = static::parsePostTypeDefinitions( $merged['post_types'], $identifiers, $warnings );
		$perPage           = static::parsePerPage( $merged['per_page'], $warnings );

		// URL 第一段同名时 taxonomy 优先：移除该类型的前缀映射，既不可路由也不生成链接。
		foreach ( $prefixes as $type => $prefix ) {
			if ( $prefix === '' ) {
				continue;
			}
			if ( ! isset( $taxonomies[ $prefix ] ) ) {
				continue;
			}

			$warnings[] = 'URL prefix ' . $prefix . ' conflicts with taxonomy ' . $prefix . '; taxonomy wins, dropping ' . $type;
			unset( $prefixes[ $type ] );
		}

		$config = array(
			'taxonomy_post_types'      => $taxonomies,
			'taxonomy_definitions'     => $taxonomyDefs,
			'post_type_url_identifier' => $identifiers,
			'post_type_url_prefix'     => $prefixes,
			'post_type_definitions'    => $definitions,
			'home_post_types'          => static::parseHomePostTypes( $merged['home_post_types'], $identifiers, $warnings ),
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
	 * 把主题 config.php 叠加到内置声明上：主题同名覆盖、保留书写顺序，内置补齐未声明项。
	 * @param mixed $themeConfig require config.php 的返回值
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, mixed> 合并后仍与 config.php 同形的声明
	 */
	private static function mergeConfig( mixed $themeConfig, array &$warnings ): array {
		$builtin = static::builtinConfig();
		if ( ! is_array( $themeConfig ) ) {
			$warnings[] = 'config.php did not return an array; using built-in content types';
			return $builtin;
		}

		$rawPostTypes = $themeConfig['post_types'] ?? array();
		if ( ! is_array( $rawPostTypes ) ) {
			$warnings[] = 'post_types is not an array';
		}

		$rawTaxonomies = $themeConfig['taxonomies'] ?? array();
		if ( ! is_array( $rawTaxonomies ) ) {
			$warnings[] = 'taxonomies is not an array';
		}

		$rawPerPage = $themeConfig['per_page'] ?? array();
		$perPage    = $builtin['per_page'];
		if ( is_array( $rawPerPage ) ) {
			$perPage = array_merge( $builtin['per_page'], $rawPerPage );
		} else {
			$warnings[] = 'per_page is not an array';
		}

		return array(
			'taxonomies'      => static::mergeNamedDefinitions( $rawTaxonomies, $builtin['taxonomies'] ),
			'post_types'      => static::mergeNamedDefinitions( $rawPostTypes, $builtin['post_types'] ),
			'home_post_types' => $themeConfig['home_post_types'] ?? $builtin['home_post_types'],
			'per_page'        => $perPage,
		);
	}

	/**
	 * 按名字合并主题声明与内置声明：主题在前保留顺序，同名字段覆盖内置，内置补齐未声明项。
	 * @param mixed $themeDefinitions 主题声明的具名定义
	 * @param array<string, array<string, mixed>> $builtinDefinitions 内置具名定义
	 * @return array<string, mixed> 合并后的具名定义
	 */
	private static function mergeNamedDefinitions( mixed $themeDefinitions, array $builtinDefinitions ): array {
		$themed = is_array( $themeDefinitions ) ? $themeDefinitions : array();
		$merged = $themed;
		foreach ( $builtinDefinitions as $name => $builtinDefinition ) {
			if ( ! isset( $merged[ $name ] ) ) {
				$merged[ $name ] = $builtinDefinition;
				continue;
			}
			if ( ! is_array( $merged[ $name ] ) ) {
				$merged[ $name ] = $builtinDefinition;
				continue;
			}

			$merged[ $name ] = array_merge( $builtinDefinition, $merged[ $name ] );
		}

		return $merged;
	}

	/**
	 * 项目内置的内容类型声明，主题声明在其上覆盖与拓展。
	 * @return array<string, mixed> 与 config.php 同形的内置声明
	 */
	private static function builtinConfig(): array {
		return array(
			'taxonomies' => array(
				'category' => array( 'label' => 'Category', 'text_domain' => 'wkr', 'hierarchical' => true, 'post_types' => array( 'post' ) ),
				'post_tag' => array( 'label' => 'Tag', 'text_domain' => 'wkr', 'hierarchical' => false, 'post_types' => array( 'post' ) ),
			),
			'post_types' => array(
				'post' => array(
					'label'          => 'Post',
					'text_domain'    => 'wkr',
					'url_identifier' => 'id',
					'url_prefix'     => 'post',
					'writable'       => true,
				),
				'page' => array(
					'label'          => 'Page',
					'text_domain'    => 'wkr',
					'url_identifier' => 'post_name',
					'url_prefix'     => '',
					'writable'       => true,
				),
			),
			'home_post_types' => array( static::DEFAULT_HOME_POST_TYPE ),
			'per_page'        => array(
				'home'    => static::DEFAULT_PER_PAGE,
				'archive' => static::DEFAULT_PER_PAGE,
			),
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
	 * 解析 post_types.<name>.writable，未声明时允许写入，非法值回落到允许。
	 * 定义保留主题原始字段，只补齐 writable，其他属性仍由专用解析器消费。
	 *
	 * @param mixed $values 主题声明的原始 post_type 定义
	 * @param array<string, string> $allowedTypes 合法的 post_type 到标识字段映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, array<string, mixed>> 归一化后的 post_type 定义
	 */
	private static function parsePostTypeDefinitions( mixed $values, array $allowedTypes, array &$warnings ): array {
		if ( ! is_array( $values ) ) {
			$warnings[] = 'post_types is not an array';

			return array();
		}

		$definitions = array();
		foreach ( $values as $type => $definition ) {
			if ( ! isset( $allowedTypes[ $type ] ) || ! is_array( $definition ) ) {
				continue;
			}

			$writable = $definition['writable'] ?? true;
			if ( ! is_bool( $writable ) ) {
				$warnings[] = 'post_types.' . $type . '.writable must be a boolean; default applied';
				$writable   = true;
			}

			$label = $definition['label'] ?? $type;
			if ( ! is_string( $label ) || $label === '' ) {
				$warnings[] = 'post_types.' . $type . '.label must be a non-empty string; type name applied';
				$label      = $type;
			}

			$textDomain = static::normalizeTextDomain( $definition['text_domain'] ?? 'wkr', 'post_types.' . $type, $warnings );

			$definition['label']       = $label;
			$definition['text_domain'] = $textDomain;
			$definition['writable']    = $writable;
			$definitions[ $type ]      = $definition;
		}

		return $definitions;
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
	 * 解析 taxonomies.<name>.label 原文，未声明时用分类法名，非法值回落到分类法名。
	 * 只保留合法分类法的定义，顺序与 taxonomy_post_types 一致。
	 *
	 * @param mixed $values 主题声明的原始 taxonomy 定义
	 * @param array<string, array<int, string>> $taxonomies 合法 taxonomy 到 post_type 列表的映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, array<string, mixed>> taxonomy 到声明属性的映射
	 */
	private static function parseTaxonomyDefinitions( mixed $values, array $taxonomies, array &$warnings ): array {
		$raw         = is_array( $values ) ? $values : array();
		$definitions = array();

		foreach ( array_keys( $taxonomies ) as $taxonomy ) {
			$definition = $raw[ $taxonomy ] ?? array();
			$label      = is_array( $definition ) ? ( $definition['label'] ?? $taxonomy ) : $taxonomy;

			if ( ! is_string( $label ) || $label === '' ) {
				$warnings[] = 'taxonomies.' . $taxonomy . '.label must be a non-empty string; taxonomy name applied';
				$label      = $taxonomy;
			}

			$domainValue = is_array( $definition ) ? ( $definition['text_domain'] ?? 'wkr' ) : 'wkr';
			$textDomain  = static::normalizeTextDomain( $domainValue, 'taxonomies.' . $taxonomy, $warnings );

			// 层级标记决定表单用层级下拉还是标签输入；未声明按 WP register_taxonomy 默认（非层级）处理。
			$hierarchicalValue = is_array( $definition ) ? ( $definition['hierarchical'] ?? false ) : false;
			if ( ! is_bool( $hierarchicalValue ) ) {
				$warnings[] = 'taxonomies.' . $taxonomy . '.hierarchical must be a boolean; non-hierarchical applied';
				$hierarchicalValue = false;
			}

			$definitions[ $taxonomy ] = array(
				'label'        => $label,
				'text_domain'  => $textDomain,
				'hierarchical' => $hierarchicalValue,
			);
		}

		return $definitions;
	}

	/**
	 * 校验标签的词表域：须为非空合法域名，非法值记警告并回落到 wkr。
	 * @param mixed $value 主题声明的域名
	 * @param string $owner 声明路径，用于警告文案
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return string 合法域名或 wkr
	 */
	private static function normalizeTextDomain( mixed $value, string $owner, array &$warnings ): string {
		if ( is_string( $value ) && preg_match( '/^[a-zA-Z0-9_-]+$/', $value ) === 1 ) {
			return $value;
		}

		$warnings[] = $owner . '.text_domain must be a non-empty domain name; wkr applied';

		return 'wkr';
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
