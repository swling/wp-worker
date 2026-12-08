<?php
declare( strict_types=1 );

namespace App\Frontend;

use App\Config;
use App\Logging\Logger;

/**
 * 当前 worker 的主题定位。
 *
 * 主题由启动期环境变量 WKR_THEME 确定，与主题钩子的加载来源保持一致；
 * 请求期只读这个名字，不再按域名解析主题。模板与内容类型声明都在 themes/{主题}/ 下。
 */
final class Theme {
	/** @var array<string, int> 首页与分类列表的默认条数 */
	private const DEFAULT_PER_PAGE = array(
		'home'    => 10,
		'archive' => 10,
	);

	/**
	 * 当前主题名：未设置时为 default，非法名字返回空串由调用方降级处理。
	 * @return string 主题目录名，或空串
	 */
	public static function name(): string {
		$raw = $_SERVER['WKR_THEME'] ?? $_ENV['WKR_THEME'] ?? '';

		if ( ! is_string( $raw ) || $raw === '' ) {
			return 'default';
		}

		return preg_match( '/^[A-Za-z0-9_-]+$/', $raw ) === 1 ? $raw : '';
	}

	/**
	 * 当前主题的根目录绝对路径。
	 * @return string themes/{主题} 的绝对路径
	 */
	public static function root(): string {
		return dirname( __DIR__, 2 ) . '/themes/' . static::name();
	}

	/**
	 * 读取主题配置文件 themes/{主题}/config.php，按主题名缓存到 worker 生命周期结束。
	 * 目前只有 routes 一段，后续主题级配置也放这里；文件缺失或结构异常时回落到空配置。
	 * 非法声明不改变运行行为，只在 debug 下汇总成一条警告日志。
	 *
	 * @return array{routes: array{taxonomies: array<string, array<int, string>>, post_types: array<string, string>, segments: array<string, string>, home_post_types: array<int, string>, per_page: array<string, int>}} 主题配置
	 */
	public static function config(): array {
		/** @var array<string, array{routes: array{taxonomies: array<string, array<int, string>>, post_types: array<string, string>, segments: array<string, string>, home_post_types: array<int, string>, per_page: array<string, int>}}> $cache */
		static $cache = array();

		$theme = static::name();

		if ( isset( $cache[ $theme ] ) ) {
			return $cache[ $theme ];
		}

		$warnings = array();
		$empty    = static::emptyConfig();
		$file     = static::root() . '/config.php';

		if ( $theme === '' ) {
			$warnings[] = 'WKR_THEME 名字非法';
		}

		if ( ! is_file( $file ) ) {
			$warnings[] = '缺少 config.php';
			static::logWarnings( $theme, $warnings );
			$cache[ $theme ] = $empty;

			return $empty;
		}

		$config = require $file;

		if ( ! is_array( $config ) ) {
			$warnings[] = 'config.php 未返回数组';
			static::logWarnings( $theme, $warnings );
			$cache[ $theme ] = $empty;

			return $empty;
		}

		if ( isset( $config['routes'] ) && ! is_array( $config['routes'] ) ) {
			$warnings[] = 'config.routes 不是数组';
		}
		$rawRoutes = isset( $config['routes'] ) && is_array( $config['routes'] ) ? $config['routes'] : array();

		$types      = static::postTypes( $rawRoutes['post_types'] ?? array(), $warnings );
		$taxonomies = static::taxonomies( $rawRoutes['taxonomies'] ?? array(), $types, $warnings );
		$segments   = static::segments( $rawRoutes['segments'] ?? array(), $types, $warnings );

		// URL 第一段同名时 taxonomy 优先：移除该类型的段映射，既不可路由也不生成链接。
		foreach ( $segments as $type => $segment ) {
			if ( $segment === '' || ! isset( $taxonomies[ $segment ] ) ) {
				continue;
			}

			$warnings[] = 'segments.' . $type . ' 与 taxonomy ' . $segment . ' 同名，按 taxonomy 优先，舍弃该类型的段映射';
			unset( $segments[ $type ] );
		}

		$cache[ $theme ] = array(
			'routes' => array(
				'taxonomies'      => $taxonomies,
				'post_types'      => $types,
				'segments'        => $segments,
				'home_post_types' => static::homePostTypes( $rawRoutes['home_post_types'] ?? array(), $types, $warnings ),
				'per_page'        => static::perPage( $rawRoutes['per_page'] ?? array(), $warnings ),
			),
		);

		static::logWarnings( $theme, $warnings );

		return $cache[ $theme ];
	}

	/**
	 * 空主题配置：没有可路由类型，首页回落 post，条数取默认值。
	 * @return array{routes: array{taxonomies: array<string, array<int, string>>, post_types: array<string, string>, segments: array<string, string>, home_post_types: array<int, string>, per_page: array<string, int>}} 空主题配置
	 */
	private static function emptyConfig(): array {
		return array(
			'routes' => array(
				'taxonomies'      => array(),
				'post_types'      => array(),
				'segments'        => array(),
				'home_post_types' => array( 'post' ),
				'per_page'        => static::DEFAULT_PER_PAGE,
			),
		);
	}

	/**
	 * 主题配置中的路由声明：taxonomy 到 post_type 列表的映射、详情页形态、
	 * URL 第一段映射、首页文章类型与首页/分类列表条数。
	 *
	 * post_types 的值只能是 id 或 post_name，决定该类型详情 URL 的唯一形态；
	 * segments 把 post_type 映射到 URL 第一段，缺省用类型名，空串表示根目录单段页面
	 * （此时形态必须是 post_name）；重复第一段只保留先声明者；home_post_types 可配一个或多个
	 * 已声明的 post_type，缺失或非法时按 post 处理；per_page 的 home / archive 为正整数，缺省 10 条。
	 * URL 第一段与 taxonomy 同名时按 taxonomy 优先，该类型的段映射被舍弃，详情页不可达且不生成链接。
	 *
	 * @return array{taxonomies: array<string, array<int, string>>, post_types: array<string, string>, segments: array<string, string>, home_post_types: array<int, string>, per_page: array<string, int>} 路由与模板使用的声明
	 */
	public static function routes(): array {
		return static::config()['routes'];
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

		$name = $theme !== '' ? $theme : '(非法主题名)';
		Logger::warning(
			'主题 ' . $name . ' 的路由配置有 ' . count( $warnings ) . ' 处问题，已按缺省处理：'
			. implode( '；', $warnings )
		);
	}

	/**
	 * 校验首页与分类列表的条数配置，非法值回落到默认值。
	 * @param mixed $values 主题声明的原始条数映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, int> 页面类型到条数的映射
	 */
	private static function perPage( mixed $values, array &$warnings ): array {
		$limits = static::DEFAULT_PER_PAGE;

		if ( ! is_array( $values ) ) {
			$warnings[] = 'per_page 不是数组';

			return $limits;
		}

		foreach ( array_keys( $limits ) as $page ) {
			if ( ! array_key_exists( $page, $values ) ) {
				continue;
			}

			$value = $values[ $page ];

			if ( ! is_int( $value ) || $value < 1 ) {
				$warnings[] = 'per_page.' . $page . ' 不是正整数，已按缺省处理';
				continue;
			}

			$limits[ $page ] = $value;
		}

		return $limits;
	}

	/**
	 * 解析 taxonomy => post_type 列表的声明，只保留已声明详情页形态的 post_type。
	 * @param mixed $values 主题声明的原始映射
	 * @param array<string, string> $types 合法的 post_type 到标识形态映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, array<int, string>> taxonomy 到 post_type 列表的映射
	 */
	private static function taxonomies( mixed $values, array $types, array &$warnings ): array {
		if ( ! is_array( $values ) ) {
			$warnings[] = 'taxonomies 不是数组';

			return array();
		}

		$taxonomies = array();

		foreach ( $values as $taxonomy => $postTypes ) {
			if ( ! is_string( $taxonomy ) || preg_match( '/^[A-Za-z0-9_-]+$/', $taxonomy ) !== 1 ) {
				$warnings[] = 'taxonomies 含非法分类法名';
				continue;
			}

			$taxonomies[ $taxonomy ] = static::typeNames( $postTypes, $types, $warnings );
		}

		return $taxonomies;
	}

	/**
	 * 解析首页文章类型；单个字符串按一个类型处理，非法声明按 post 处理。
	 * @param mixed $values 主题声明的原始列表
	 * @param array<string, string> $types 合法的 post_type 到标识形态映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<int, string> 首页文章类型列表
	 */
	private static function homePostTypes( mixed $values, array $types, array &$warnings ): array {
		$names = static::typeNames( $values, $types, $warnings );

		if ( $names !== array() ) {
			return $names;
		}

		if ( $values !== array() ) {
			$warnings[] = 'home_post_types 无有效项，已回落到 post';
		}

		return array( 'post' );
	}

	/**
	 * 过滤出合法的类型名，可限定在已声明的 post_type 范围内。
	 * @param mixed $values 单个类型名或类型名列表
	 * @param array<string, string> $types 允许的类型映射，空数组表示不限制
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<int, string> 合法的类型名列表
	 */
	private static function typeNames( mixed $values, array $types, array &$warnings ): array {
		if ( is_string( $values ) ) {
			$values = array( $values );
		}
		if ( ! is_array( $values ) ) {
			$warnings[] = '类型列表不是字符串或数组';

			return array();
		}

		$names = array();

		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || preg_match( '/^[A-Za-z0-9_-]+$/', $value ) !== 1 ) {
				$warnings[] = '类型列表含非法类型名';
				continue;
			}
			if ( $types !== array() && ! isset( $types[ $value ] ) ) {
				$warnings[] = '类型 ' . $value . ' 未在 post_types 中声明';
				continue;
			}

			$names[] = $value;
		}

		return $names;
	}

	/**
	 * 过滤 post_type => 标识形态的映射，只接受 id / post_name 两种声明。
	 * @param mixed $values 主题声明的原始映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, string> 合法的类型名到标识形态的映射
	 */
	private static function postTypes( mixed $values, array &$warnings ): array {
		if ( ! is_array( $values ) ) {
			$warnings[] = 'post_types 不是数组';

			return array();
		}

		$types = array();

		foreach ( $values as $type => $style ) {
			if ( ! is_string( $type ) || preg_match( '/^[A-Za-z0-9_-]+$/', $type ) !== 1 ) {
				$warnings[] = 'post_types 含非法类型名';
				continue;
			}
			if ( $style === 'id' || $style === 'post_name' ) {
				$types[ $type ] = $style;
				continue;
			}

			$warnings[] = 'post_types.' . $type . ' 的形态非法，仅支持 id / post_name';
		}

		return $types;
	}

	/**
	 * 解析 post_type => URL 第一段的映射；未声明的类型用类型名，空串表示根目录页面。
	 * 根目录页面只能按 post_name 访问；重复的第一段保留先声明者，舍弃后声明者。
	 *
	 * @param mixed $values 主题声明的原始映射
	 * @param array<string, string> $types 合法的类型名到标识形态映射
	 * @param array<int, string> $warnings 解析期收集的问题描述
	 * @return array<string, string> 类型名到 URL 第一段的映射
	 */
	private static function segments( mixed $values, array $types, array &$warnings ): array {
		$segments = array();

		foreach ( array_keys( $types ) as $type ) {
			$segments[ $type ] = $type;
		}

		if ( ! is_array( $values ) ) {
			$warnings[] = 'segments 不是数组';

			return $segments;
		}

		foreach ( $values as $type => $segment ) {
			if ( ! is_string( $type ) || ! isset( $types[ $type ] ) ) {
				$warnings[] = 'segments 含未声明的 post_type';
				continue;
			}
			if ( ! is_string( $segment ) || preg_match( '/^[A-Za-z0-9_-]*$/', $segment ) !== 1 ) {
				$warnings[] = 'segments.' . $type . ' 不是合法的 URL 段名';
				continue;
			}
			if ( $segment === '' && $types[ $type ] !== 'post_name' ) {
				$warnings[] = 'segments.' . $type . ' 设为空串但形态不是 post_name，已忽略';
				continue;
			}

			$segments[ $type ] = $segment;
		}

		$used     = array();
		$resolved = array();

		foreach ( $segments as $type => $segment ) {
			// 根目录页面不占 URL 段，多个类型可同时声明。
			if ( $segment === '' ) {
				$resolved[ $type ] = $segment;
				continue;
			}
			if ( isset( $used[ $segment ] ) ) {
				$warnings[] = 'URL 段 ' . $segment . ' 被 ' . $used[ $segment ] . ' 与 ' . $type . ' 同时使用，按先声明处理，舍弃 ' . $type;
				continue;
			}

			$used[ $segment ]  = $type;
			$resolved[ $type ] = $segment;
		}

		return $resolved;
	}
}
