<?php
declare( strict_types=1 );

namespace App\DB\Query;

use App\DB\Loader\AnalysisLoader;
use App\DB\Loader\AttachmentLoader;
use App\DB\Loader\PostDataLoader;
use App\DB\Table\Wpdb;

/**
 * posts 查询编排类：参考 WP_Query 精简而来。
 *
 * 只保留 posts 专属部分：默认参数、posts 字段条件、tax_query、绑定、钩子名与输出列白名单。
 * 分页、SQL 拼装、排序、meta_query / date_query 由 AbstractQuery 统一处理。
 * 输出列在 selectColumns() 收窄，排除 post_password / post_content_filtered 等不宜外泄的列；
 * omit_content 可再去掉 post_content，供列表页省掉正文的读取开销。
 *
 * 列表查询分两步：先用共享子句只取 ID，再按主键 IN 回表取完整行并按 ID 序列还原顺序。
 * 这样 GROUP BY / ORDER BY 的临时表不带 post_content 等大字段，回表只走主键；
 * omit_content 开启后回表也不读正文。
 * posts_per_page 为 -1 时跳过拆分，避免拼出超长 IN。
 *
 * 扩展点：
 * - wkr_posts_pre_query：执行前过滤查询参数，返回数组作为最终参数；
 * - wkr_posts_clauses：过滤共享子句，两条 SQL 都使用过滤后的结果；
 * - wkr_posts_request：过滤最终取行 SQL，ID 查询不过该钩子；
 * - wkr_posts_results：过滤最终取行结果，仍只触发一次；
 *   结果钩子返回后本类再按开关预取 meta / term，预热的是最终返回的行。
 * clauses / request / results 的回调第二个参数是最终查询参数，需 acceptedArgs=2。
 */
final class PostsQuery extends AbstractQuery {
	/** @var array<string, mixed> */
	protected const DEFAULT_ARGS = array(
		'post_type'              => 'post',
		'post_status'            => 'publish',
		'update_post_meta_cache' => true,
		'update_post_term_cache' => true,
		'cache_thumbnails'       => true,
		'cache_views'            => true,
		'omit_content'           => false,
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
	 * 把 omit_content 与两个预热开关归一成布尔，供无参方法读取。
	 *
	 * API 参数经 parser 已是布尔，前端模板直接传数组时可能是 'true' / 'false' 字符串，这里统一。
	 *
	 * @return void
	 */
	#[\Override]
	protected function parseArgs(): void {
		foreach ( array( 'omit_content', 'cache_thumbnails', 'cache_views' ) as $key ) {
			$value = $this->args[ $key ] ?? null;
			if ( is_string( $value ) ) {
				$this->args[ $key ] = $value === 'true';
			} elseif ( $value !== null ) {
				$this->args[ $key ] = (bool) $value;
			}
		}
	}

	/**
	 * 结果钩子之后按缓存开关预取关联数据；参数已由基类规整。
	 *
	 * meta / term 与缩略图附件、浏览量统计统一在这里预热：API 与前端模板查询都走
	 * queryResolved()，因此两处共用同一份请求内缓存，逐条读取函数直接命中。
	 * 顺序固定——先 meta，缩略图预热才能从 wnd_meta 读 _thumbnail_id。
	 *
	 * @param array<int, array<string, mixed>> $rows 经过 results 钩子的结果行
	 * @return array<int, array<string, mixed>> 最终返回的结果行
	 */
	#[\Override]
	protected function afterQuery( array $rows ): array {
		$ids = $this->collectRowIds( $rows );

		if ( $ids === array() ) {
			return $rows;
		}

		if ( ! empty( $this->args['update_post_meta_cache'] ) ) {
			$this->loader->primeMeta( $ids );
		}

		if ( ! empty( $this->args['update_post_term_cache'] ) ) {
			$this->loader->primeTerms( $ids );
		}

		if ( ! empty( $this->args['cache_thumbnails'] ) ) {
			$this->primeThumbnails( $ids );
		}

		if ( ! empty( $this->args['cache_views'] ) ) {
			( new AnalysisLoader() )->prime( $ids );
		}

		return $rows;
	}

	/**
	 * 取出结果行中有效的主键。
	 *
	 * @param array<int, array<string, mixed>> $rows 结果行
	 * @return array<int, int> 大于 0 的主键列表
	 */
	private function collectRowIds( array $rows ): array {
		$ids = array();

		foreach ( $rows as $row ) {
			$id = (int) ( $row['ID'] ?? 0 );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * 预热缩略图附件：先从已预热的 meta 收集 _thumbnail_id，再批量取附件。
	 *
	 * @param array<int, int> $ids 帖子主键列表
	 * @return void
	 */
	private function primeThumbnails( array $ids ): void {
		$thumbnailIds = $this->collectThumbnailIds( $ids );

		if ( $thumbnailIds === array() ) {
			return;
		}

		( new AttachmentLoader() )->prime( $thumbnailIds );
	}

	/**
	 * 从已预热的 meta 中收集缩略图附件 ID，只读内存，不逐条查库。
	 *
	 * @param array<int, int> $ids 帖子主键列表
	 * @return array<int, int> 缩略图附件 ID 列表
	 */
	private function collectThumbnailIds( array $ids ): array {
		$thumbnailIds = array();

		foreach ( $ids as $id ) {
			$wndMeta = $this->loader->getMeta( $id )['wnd_meta'][0] ?? null;
			if ( ! is_array( $wndMeta ) ) {
				continue;
			}

			$thumbnailId = (int) ( $wndMeta['_thumbnail_id'] ?? 0 );
			if ( $thumbnailId > 0 ) {
				$thumbnailIds[] = $thumbnailId;
			}
		}

		return $thumbnailIds;
	}

	/**
	 * 先取 ID 再按主键批量取行；空 ID 直接返回空数组，结果钩子由基类统一触发。
	 *
	 * @return array<int, array<string, mixed>> 原始查询结果行
	 */
	#[\Override]
	protected function execute(): array {
		if ( (int) $this->args['posts_per_page'] === -1 ) {
			return parent::execute();
		}

		$clauses = $this->makeClauses();
		$ids     = $this->queryIds( $clauses );

		if ( $ids === array() ) {
			return array();
		}

		$rows = $this->queryRows( $clauses, $ids );

		return $this->sortRowsByIds( $rows, $ids );
	}

	/**
	 * 用共享子句只取主键列。
	 *
	 * @param array<string, string> $clauses 已过滤的 SQL 子句
	 * @return array<int, int> 命中的主键列表，顺序由 SQL 的 ORDER BY 决定
	 */
	private function queryIds( array $clauses ): array {
		$sql = $this->buildSql( $clauses, $this->idColumn() );
		$ids = array();

		foreach ( $this->wpdb->get_col( $sql ) as $id ) {
			$ids[] = (int) $id;
		}

		return $ids;
	}

	/**
	 * 按主键回表取完整行；ID 已分页，这里不再套原 offset。
	 *
	 * @param array<string, string> $clauses 已过滤的 SQL 子句
	 * @param array<int, int>       $ids     主键列表
	 * @return array<int, array<string, mixed>> 未排序的结果行
	 */
	private function queryRows( array $clauses, array $ids ): array {
		$condition = $this->idColumn() . ' IN (' . implode( ', ', $ids ) . ')';

		if ( $clauses['where'] !== '' ) {
			$condition = $clauses['where'] . ' AND ' . $condition;
		}

		$clauses['where'] = $condition;
		$clauses['limit'] = 'LIMIT ' . count( $ids );

		return $this->runClauses( $clauses );
	}

	/**
	 * 按主键列表还原结果顺序，忽略两步之间被删除的行。
	 *
	 * @param array<int, array<string, mixed>> $rows 回表结果
	 * @param array<int, int>                  $ids  主键列表
	 * @return array<int, array<string, mixed>> 与 ID 查询同序的结果行
	 */
	private function sortRowsByIds( array $rows, array $ids ): array {
		$key     = $this->bindings->primaryKey;
		$mapped  = array();

		foreach ( $rows as $row ) {
			$mapped[ (int) $row[ $key ] ] = $row;
		}

		$ordered = array();

		foreach ( $ids as $id ) {
			if ( ! isset( $mapped[ $id ] ) ) {
				continue;
			}

			$ordered[] = $mapped[ $id ];
		}

		return $ordered;
	}

	/**
	 * 当前表的主键列，带表名前缀。
	 *
	 * @return string 主键列表达式
	 */
	private function idColumn(): string {
		return $this->bindings->table . '.' . $this->bindings->primaryKey;
	}

	/**
	 * 给结果行挂上全部列表展示字段：meta / terms / 缩略图 / 浏览量。
	 *
	 * 与 query() 分开，保留查询类返回原始 posts 行的语义。四类字段由 loader 在同一遍
	 * 循环内补齐，调用点不再逐项追加。
	 *
	 * @param array<int, array<string, mixed>> $rows query() 的返回行。
	 * @return array<int, array<string, mixed>> 附带展示字段的结果行。
	 */
	public function attachRelatedData( array $rows ): array {
		return $this->loader->attach( $rows );
	}

	/**
	 * 输出列收窄到白名单，排除 post_password 等不宜外泄的列；omit_content 再去掉正文。
	 *
	 * @return string SELECT 与 FROM 之间的列表达式
	 */
	#[\Override]
	protected function selectColumns(): string {
		$table   = $this->bindings->table;
		$columns = static::OUTPUT_COLUMNS;

		if ( ! empty( $this->args['omit_content'] ) ) {
			$columns = array_values( array_diff( $columns, array( 'post_content' ) ) );
		}

		return implode( ', ', array_map( static fn ( string $column ): string => $table . '.' . $column, $columns ) );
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
	 * posts 查询的参数与 SQL 过滤器标签。
	 *
	 * @return array{pre_query: string, clauses: string, request: string, results: string} 四个钩子名
	 */
	#[\Override]
	protected function hooks(): array {
		return array(
			'pre_query' => 'wkr_posts_pre_query',
			'clauses'   => 'wkr_posts_clauses',
			'request'   => 'wkr_posts_request',
			'results'   => 'wkr_posts_results',
		);
	}

	/**
	 * 收集 posts 字段与公共的 meta_query / date_query 条件。
	 *
	 * @return array<int, string> 已转义的条件片段
	 */
	#[\Override]
	protected function where(): array {
		return array_merge( $this->fields->build( $this->args ), $this->commonWhere() );
	}

	/**
	 * tax_query 的 JOIN / WHERE / GROUP BY 片段。
	 *
	 * @return array{join: string, where: string, groupby: string} 附加到主查询的片段
	 */
	#[\Override]
	protected function objectClauses(): array {
		$tax = $this->tax->build( $this->args['tax_query'] ?? array() );

		if ( $tax === null ) {
			return array( 'join' => '', 'where' => '', 'groupby' => '' );
		}

		return $tax;
	}
}
