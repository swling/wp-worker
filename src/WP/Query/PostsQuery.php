<?php
declare( strict_types=1 );

namespace App\WP\Query;

use App\WP\DB\Wpdb;

/**
 * posts 查询编排类：参考 WP_Query 精简而来。
 *
 * 只保留 posts 专属部分：默认参数、posts 字段条件、tax_query、绑定、钩子名与输出列白名单。
 * 分页、SQL 拼装、排序、meta_query / date_query 由 AbstractQuery 统一处理。
 * 输出列在 selectColumns() 收窄，排除 post_password / post_content_filtered 等不宜外泄的列。
 *
 * 扩展点（回调第二个参数均为本次查询参数，需 acceptedArgs=2）：
 * - wpapi_posts_clauses：过滤 array( join, where, groupby, orderby, limit )；
 * - wpapi_posts_request：过滤最终 SQL 全文；
 * - wpapi_posts_results：过滤结果行，供调用方按 ID 批量预热自定义统计；
 *   结果钩子返回后本类再按开关预取 meta / term，预热的是最终返回的行。
 */
final class PostsQuery extends AbstractQuery {
	/** @var array<string, mixed> */
	protected const DEFAULT_ARGS = array(
		'post_type'              => 'post',
		'post_status'            => 'publish',
		'cache_results'          => true,
		'update_post_meta_cache' => true,
		'update_post_term_cache' => true,
		'order'                  => 'DESC',
		'posts_per_page'         => 10,
		'paged'                  => 1,
		'offset'                 => null,
	);

	/** @var array<int, string> */
	private const ORDER_COLUMNS = array(
		'post_date',
		'post_modified',
		'post_title',
		'menu_order',
		'comment_count',
		'post_author',
		'ID',
	);

	/** @var array<int, string> */
	private const DATE_COLUMNS = array( 'post_date', 'post_modified' );

	/** @var array<int, string> */
	private const OUTPUT_COLUMNS = array(
		'ID',
		'post_author',
		'post_date',
		'post_date_gmt',
		'post_title',
		'post_content',
		'post_excerpt',
		'post_status',
		'post_name',
		'post_parent',
		'guid',
		'menu_order',
		'post_type',
		'post_mime_type',
		'comment_count',
		'post_modified',
		'post_modified_gmt',
	);

	private readonly PostsFieldQuery $fields;

	private readonly TaxQuery $tax;

	private readonly PostDataLoader $loader;

	/**
	 * 从 $GLOBALS['wpdb'] 取当前域名的连接，与 Row 的取连接方式一致。
	 */
	public function __construct() {
		parent::__construct();

		$this->fields = new PostsFieldQuery( $this->wpdb );
		$this->tax    = new TaxQuery( $this->wpdb, $this->bindings );
		$this->loader = new PostDataLoader();
	}

	/**
	 * 查询结果经结果钩子改写后，按缓存开关预取这批 post 的 meta / term。
	 *
	 * @param array<string, mixed> $args 查询参数。
	 * @return array<int, array<string, mixed>> 最终查询结果行。
	 */
	#[\Override]
	public function query( array $args = array() ): array {
		$args = array_merge( static::DEFAULT_ARGS, $args );
		$rows = parent::query( $args );
		$this->loader->prime( $rows, $args );

		return $rows;
	}

	/**
	 * 给已经查出的结果行挂上 meta / term，供接口输出。
	 *
	 * 与 query() 分开，保留查询类返回原始 posts 行的语义；调用方决定是否附带关联数据。
	 *
	 * @param array<int, array<string, mixed>> $rows query() 的返回行。
	 * @return array<int, array<string, mixed>> 附加 meta / terms 的结果行。
	 */
	public function attachMetaAndTerms( array $rows ): array {
		return $this->loader->attach( $rows );
	}

	/**
	 * 输出列收窄到白名单，排除 post_password 等不宜外泄的列。
	 *
	 * @return string SELECT 与 FROM 之间的列表达式
	 */
	#[\Override]
	protected function selectColumns(): string {
		$table   = $this->bindings->table;
		$columns = array_map( static fn ( string $column ): string => $table . '.' . $column, static::OUTPUT_COLUMNS );

		return implode( ', ', $columns );
	}

	/**
	 * posts 表名、主键、meta 外键与字段白名单。
	 *
	 * @param Wpdb $wpdb 当前域名的 $wpdb 兼容实例
	 * @return QueryBindings 查询绑定
	 */
	#[\Override]
	protected function makeBindings( Wpdb $wpdb ): QueryBindings {
		return new QueryBindings( array(
			'table'        => $wpdb->posts,
			'primaryKey'   => 'ID',
			'metaTable'    => $wpdb->postmeta,
			'foreignKey'   => 'post_id',
			'orderColumns' => static::ORDER_COLUMNS,
			'dateColumns'  => static::DATE_COLUMNS,
		) );
	}

	/**
	 * posts 查询的 SQL 与结果过滤器标签。
	 *
	 * @return array{clauses: string, request: string, results: string} 三个钩子名
	 */
	#[\Override]
	protected function hooks(): array {
		return array(
			'clauses' => 'wpapi_posts_clauses',
			'request' => 'wpapi_posts_request',
			'results' => 'wpapi_posts_results',
		);
	}

	/**
	 * 收集 posts 字段与公共的 meta_query / date_query 条件。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return array<int, string> 已转义的条件片段
	 */
	#[\Override]
	protected function where( array $args ): array {
		return array_merge( $this->fields->build( $args ), $this->commonWhere( $args ) );
	}

	/**
	 * tax_query 的 JOIN / WHERE / GROUP BY 片段。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return array{join: string, where: string, groupby: string} 附加到主查询的片段
	 */
	#[\Override]
	protected function objectClauses( array $args ): array {
		$tax = $this->tax->build( $args['tax_query'] ?? array() );

		if ( $tax === null ) {
			return array( 'join' => '', 'where' => '', 'groupby' => '' );
		}

		return $tax;
	}
}
