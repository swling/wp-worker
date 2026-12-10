<?php
declare( strict_types=1 );

namespace App\Api\Query;

use InvalidArgumentException;
use function current_user_can;
use function get_current_user_id;

/**
 * GET 查询串到 WP_Query 参数的转换器，参考 Wnd_Filter_Query::parse_query_vars。
 *
 * 参数形态转换与合规性校验都在这里完成，API 层不再重复校验：
 * - 短别名：type / status / search / pages / number 映射到 WP_Query 参数；
 * - 前缀：_post_ 映射 posts 字段，_meta_ 映射等值或 EXISTS 条款，_term_ 映射分类条款；
 * - 白名单键原样透传，让 date_query 等结构化参数可由调用方直接构造；
 * - 字符串 'true' / 'false' 转成布尔值；
 * - status 默认只允许 publish，可由 filter 放行其他状态；order / 分页做枚举与正整数校验；
 *   post_type 不设白名单。
 *
 * 白名单之外的键直接忽略：$_GET 由客户端控制，不能把任意键送进查询层。
 * 复杂结构（meta_query / tax_query / date_query）支持 JSON 字符串，便于真机测试。
 * 字段值合规性（如 orderby 白名单）仍由查询类负责，转换器只保证参数形态正确。
 */
final class PostsQueryParamsParser {
	/** @var array<string, string> */
	private const ALIASES = array(
		'type'     => 'post_type',
		'status'   => 'post_status',
		'search'   => 's',
		'pages'    => 'paged',
		'number'   => 'posts_per_page',
		'page'     => 'paged',
		'per_page' => 'posts_per_page',
	);

	/** @var array<int, string> */
	private const POST_FIELDS = array(
		'p',
		'post_parent',
		'author',
		'post__in',
		'post__not_in',
		'post_type',
		'post_status',
		'post_name',
		'name',
		's',
		'orderby',
		'order',
		'posts_per_page',
		'paged',
		'offset',
	);

	/** @var array<int, string> */
	private const PASSTHROUGH = array(
		'p',
		'post_parent',
		'author',
		'post__in',
		'post__not_in',
		'post_type',
		'post_status',
		'post_name',
		'name',
		's',
		'orderby',
		'order',
		'posts_per_page',
		'paged',
		'offset',
		'meta_query',
		'tax_query',
		'date_query',
		'cache_results',
		'update_post_meta_cache',
		'update_post_term_cache',
		'omit_content',
	);

	/** @var array<int, string> */
	private const BOOL_KEYS = array( 'cache_results', 'update_post_meta_cache', 'update_post_term_cache', 'omit_content' );

	/** @var array<int, string> */
	private const JSON_KEYS = array( 'meta_query', 'tax_query', 'date_query' );

	/** @var array<int, string> */
	private const LIST_KEYS = array( 'post__in', 'post__not_in' );

	/** @var array<int, string> */
	private const DEFAULT_STATUSES = array( 'publish' );

	/** @var array<int, string> 管理面板查询可用的全部已知状态。 */
	private const ADMIN_STATUSES = array( 'publish', 'future', 'private', 'pending', 'draft', 'auto-draft' );

	/** @var array<int, string> */
	private const ORDERS = array( 'ASC', 'DESC' );

	private const DEFAULT_PER_PAGE = 20;
	private const MAX_PER_PAGE     = 100;

	/**
	 * 把查询串参数转换成 PostsQuery 参数。
	 *
	 * @param array<string, mixed> $query 查询串参数，来自 Request::query()
	 * @return array<string, mixed> 已转换的查询参数；未知键被忽略
	 */
	public static function parse( array $query ): array {
		$args = array();

		foreach ( $query as $key => $value ) {
			if ( isset( static::ALIASES[ $key ] ) ) {
				$args[ static::ALIASES[ $key ] ] = $value;
				continue;
			}

			if ( str_starts_with( $key, '_meta_' ) ) {
				static::appendMeta( $args, substr( $key, 6 ), $value );
				continue;
			}

			if ( str_starts_with( $key, '_term_' ) ) {
				static::appendTerm( $args, substr( $key, 6 ), $value );
				continue;
			}

			if ( str_starts_with( $key, '_post_' ) ) {
				static::setPostField( $args, substr( $key, 6 ), $value );
				continue;
			}

			if ( ! in_array( $key, static::PASSTHROUGH, true ) ) {
				continue;
			}

			$args[ $key ] = static::normalizeValue( $key, $value );
		}

		static::validateScalar( $args, 's', 'search' );
		static::normalizePagination( $args );
		$context = (string) ( $query['context'] ?? '' );
		static::normalizeStatus( $args, $context );
		static::scopeAdminQuery( $args, $context );
		static::normalizeOrder( $args );

		return $args;
	}

	/**
	 * 把字符串布尔值转成实体布尔值，其余值保持原样。
	 *
	 * @param mixed $value 查询串值
	 * @return mixed 归一化后的值
	 */
	private static function normalizeScalar( mixed $value ): mixed {
		if ( $value === 'false' ) {
			return false;
		}

		if ( $value === 'true' ) {
			return true;
		}

		return $value;
	}

	/**
	 * 按参数类别规整值：结构化参数解 JSON，ID 列表按逗号拆分。
	 *
	 * @param string $key   参数名
	 * @param mixed  $value 归一化后的值
	 * @return mixed 规整后的值
	 */
	private static function normalizeValue( string $key, mixed $value ): mixed {
		if ( in_array( $key, static::BOOL_KEYS, true ) ) {
			return static::normalizeScalar( $value );
		}

		if ( in_array( $key, static::JSON_KEYS, true ) ) {
			return static::decodeJson( $key, $value );
		}

		if ( in_array( $key, static::LIST_KEYS, true ) ) {
			return static::splitIds( $value );
		}

		return $value;
	}

	/**
	 * 解析结构化查询参数的 JSON 字符串；数组原样返回。
	 *
	 * @param string $key   参数名，用于错误信息
	 * @param mixed  $value JSON 字符串或数组
	 * @return array<string, mixed> 解析后的参数数组
	 */
	private static function decodeJson( string $key, mixed $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}

		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( "{$key} 必须是 JSON 字符串或数组" );
		}

		if ( $value === '' ) {
			return array();
		}

		$decoded = json_decode( $value, true );

		if ( ! is_array( $decoded ) ) {
			throw new InvalidArgumentException( "{$key} 的 JSON 格式非法" );
		}

		return $decoded;
	}

	/**
	 * 把逗号分隔的字符串转成整数 ID 数组；数组值过滤后保留。
	 *
	 * @param mixed $value 字符串或数组
	 * @return array<int, int> 整数 ID 列表
	 */
	private static function splitIds( mixed $value ): array {
		if ( $value === null || $value === '' ) {
			return array();
		}

		$items = is_array( $value ) ? $value : explode( ',', (string) $value );
		$ids   = array();

		foreach ( $items as $item ) {
			if ( ! is_numeric( $item ) ) {
				throw new InvalidArgumentException( 'ID 列表只能包含数字' );
			}

			$ids[] = (int) $item;
		}

		return $ids;
	}

	/**
	 * 追加一条 meta_query 等值或存在性条款。
	 *
	 * @param array<string, mixed> $args  目标参数数组，按引用修改
	 * @param string               $key   meta_key
	 * @param mixed                $value 查询值；exists / not_exists 转为存在性比较
	 * @return void 无返回值
	 */
	private static function appendMeta( array &$args, string $key, mixed $value ): void {
		if ( $value === 'exists' ) {
			$args['meta_query'][] = array( 'key' => $key, 'compare' => 'EXISTS' );
			return;
		}

		if ( $value === 'not_exists' ) {
			$args['meta_query'][] = array( 'key' => $key, 'compare' => 'NOT EXISTS' );
			return;
		}

		$args['meta_query'][] = array( 'key' => $key, 'value' => $value, 'compare' => '=' );
	}

	/**
	 * 追加一条 tax_query 条款；数字按 term_id，其余按 slug 匹配。
	 *
	 * @param array<string, mixed> $args     目标参数数组，按引用修改
	 * @param string               $taxonomy 分类法名
	 * @param mixed                $value    查询值
	 * @return void 无返回值
	 */
	private static function appendTerm( array &$args, string $taxonomy, mixed $value ): void {
		$args['tax_query'][] = array(
			'taxonomy' => $taxonomy,
			'field'    => is_numeric( $value ) ? 'term_id' : 'slug',
			'terms'    => $value,
		);
	}

	/**
	 * 写入一个 posts 字段，字段必须在白名单内。
	 *
	 * @param array<string, mixed> $args  目标参数数组，按引用修改
	 * @param string               $field posts 字段名
	 * @param mixed                $value 查询值
	 * @return void 无返回值
	 */
	private static function setPostField( array &$args, string $field, mixed $value ): void {
		if ( ! in_array( $field, static::POST_FIELDS, true ) ) {
			return;
		}

		if ( in_array( $field, static::LIST_KEYS, true ) ) {
			$value = static::splitIds( $value );
		}

		$args[ $field ] = $value;
	}

	/**
	 * 搜索词必须是标量，归一化为字符串，避免数组进入查询层。
	 *
	 * @param array<string, mixed> $args  目标参数数组，按引用修改
	 * @param string               $key   参数名
	 * @param string               $label 错误提示使用的对外名称
	 * @return void 无返回值
	 */
	private static function validateScalar( array &$args, string $key, string $label ): void {
		if ( ! array_key_exists( $key, $args ) ) {
			return;
		}

		if ( ! is_scalar( $args[ $key ] ) ) {
			throw new InvalidArgumentException( "{$label} 必须是字符串" );
		}

		$args[ $key ] = (string) $args[ $key ];
	}

	/**
	 * 规范化分页：空值取默认值，其余必须是正整数，per_page 不超过上限。
	 *
	 * @param array<string, mixed> $args 目标参数数组，按引用修改
	 * @return void 无返回值
	 */
	private static function normalizePagination( array &$args ): void {
		$page = static::positiveInt( $args['paged'] ?? null, 1 );

		if ( $page === null ) {
			throw new InvalidArgumentException( 'page 必须为正整数' );
		}

		$perPage = static::positiveInt( $args['posts_per_page'] ?? null, static::DEFAULT_PER_PAGE );

		if ( $perPage === null || $perPage > static::MAX_PER_PAGE ) {
			throw new InvalidArgumentException( 'per_page 必须是 1 到 ' . static::MAX_PER_PAGE . ' 之间的整数' );
		}

		$args['paged']          = $page;
		$args['posts_per_page'] = $perPage;
	}

	/**
	 * 空值取默认值；非空必须是正整数，否则返回 null。
	 *
	 * @param mixed $value    查询串值
	 * @param int   $default  缺省值
	 * @return ?int 规范化后的正整数，非法值返回 null
	 */
	private static function positiveInt( mixed $value, int $default ): ?int {
		if ( $value === null || $value === '' ) {
			return $default;
		}

		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return null;
		}

		if ( ! ctype_digit( (string) $value ) || (int) $value < 1 ) {
			return null;
		}

		return (int) $value;
	}

	/**
	 * 允许查询的状态默认只有 publish，外部可通过 filter 放行其他状态。
	 *
	 * @return array<int, string> 允许的状态列表
	 */
	private static function allowedStatuses(): array {
		$statuses = apply_filters( 'wkr_posts_public_statuses', static::DEFAULT_STATUSES );

		if ( ! is_array( $statuses ) ) {
			return static::DEFAULT_STATUSES;
		}

		$allowed = array();

		foreach ( $statuses as $status ) {
			if ( ! is_string( $status ) ) {
				continue;
			}

			$allowed[] = $status;
		}

		return $allowed;
	}

	/**
	 * 状态必须在允许的列表中：公开查询走 wkr_posts_public_statuses 白名单（默认 publish）；
	 * context=admin 且当前用户持有 edit_posts 时，可按全部已知状态过滤，缺省查全部状态。
	 * 作者范围由 scopeAdminQuery() 另行追加，避免这里放开状态后越权读到他人内容。
	 *
	 * @param array<string, mixed> $args    目标参数数组，按引用修改
	 * @param string               $context 查询上下文，admin 为管理面板查询
	 * @return void 无返回值，状态非法抛 InvalidArgumentException
	 */
	private static function normalizeStatus( array &$args, string $context ): void {
		$status = (string) ( $args['post_status'] ?? '' );

		if ( $context === 'admin' && current_user_can( 'edit_posts' ) ) {
			if ( $status === '' ) {
				$args['post_status'] = static::ADMIN_STATUSES;

				return;
			}

			if ( ! in_array( $status, static::ADMIN_STATUSES, true ) ) {
				throw new InvalidArgumentException( 'status 不在允许的范围内' );
			}

			$args['post_status'] = $status;

			return;
		}

		if ( $status === '' ) {
			$status = 'publish';
		}

		if ( ! in_array( $status, static::allowedStatuses(), true ) ) {
			throw new InvalidArgumentException( 'status 不在允许的范围内' );
		}

		$args['post_status'] = $status;
	}

	/**
	 * 面板查询的作者范围：持有 manage_others 的用户可跨作者查询；
	 * 其余登录用户强制限定为当前作者，防止 edit_posts 被放大成读取他人内容的权限。
	 * 公开查询与匿名请求不受影响。
	 *
	 * @param array<string, mixed> $args    目标参数数组，按引用修改
	 * @param string               $context 查询上下文，admin 为管理面板查询
	 * @return void 无返回值
	 */
	private static function scopeAdminQuery( array &$args, string $context ): void {
		if ( $context !== 'admin' || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		if ( current_user_can( 'manage_others' ) ) {
			return;
		}

		$args['author'] = get_current_user_id();
	}

	/**
	 * 排序方向转大写后必须在枚举内，默认 DESC。
	 *
	 * @param array<string, mixed> $args 目标参数数组，按引用修改
	 * @return void 无返回值
	 */
	private static function normalizeOrder( array &$args ): void {
		$order = strtoupper( (string) ( $args['order'] ?? 'DESC' ) );

		if ( ! in_array( $order, static::ORDERS, true ) ) {
			throw new InvalidArgumentException( 'order 只能是 ASC 或 DESC' );
		}

		$args['order'] = $order;
	}
}
