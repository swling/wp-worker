<?php
declare( strict_types=1 );

namespace App\WP\Query;

use App\WP\DB\Wpdb;
use InvalidArgumentException;
use LogicException;
use function apply_filters;

/**
 * 查询编排基类：统一默认值合并、分页、SQL 拼装与钩子触发。
 *
 * 子类只提供对象绑定、钩子名与自己的 WHERE 条件；排序、meta_query、date_query
 * 由基类统一处理，查询结果行执行后交给子类的 results 钩子。pre_query 在执行前
 * 把合并默认值后的参数交给钩子改写；posts / users / comments 的编排类共用这份逻辑。
 */
abstract class AbstractQuery {
	/** @var array<string, mixed> */
	protected const DEFAULT_ARGS = array(
		'order'          => 'DESC',
		'posts_per_page' => 10,
		'paged'          => 1,
		'offset'         => null,
	);

	protected readonly Wpdb $wpdb;

	protected readonly QueryBindings $bindings;

	private readonly OrderQuery $order;

	private readonly MetaQuery $meta;

	private readonly DateQuery $date;

	/**
	 * 从 $GLOBALS['wpdb'] 取当前域名的连接，并构造子类提供的绑定。
	 */
	public function __construct() {
		global $wpdb;

		if ( ! $wpdb instanceof Wpdb ) {
			throw new LogicException( '查询类需要 $GLOBALS[\'wpdb\'] 已初始化为 Wpdb 实例' );
		}

		$this->wpdb     = $wpdb;
		$this->bindings = $this->makeBindings( $wpdb );
		$this->order    = new OrderQuery( $this->bindings );
		$this->meta     = new MetaQuery( $wpdb, $this->bindings );
		$this->date     = new DateQuery( $wpdb, $this->bindings );
	}

	/**
	 * 合并默认参数后先由 pre_query 钩子改写，再执行查询并触发 results 钩子。
	 *
	 * 子类通过 execute() 提供取行方式（含两步查询），不再自行触发结果钩子。
	 *
	 * @param array<string, mixed> $args 查询参数
	 * @return array<int, array<string, mixed>> 查询结果；无匹配时为空数组
	 */
	public function query( array $args = array() ): array {
		$args = array_merge( static::DEFAULT_ARGS, $args );
		$args = apply_filters( $this->hooks()['pre_query'], $args );

		if ( ! is_array( $args ) ) {
			throw new InvalidArgumentException( '查询参数钩子必须返回数组' );
		}

		$rows = $this->execute( $args );
		$rows = apply_filters( $this->hooks()['results'], $rows, $args );

		return $this->afterQuery( $rows, $args );
	}

	/**
	 * 结果钩子之后的扩展点：子类按最终参数预热关联数据。
	 *
	 * @param array<int, array<string, mixed>> $rows 经过 results 钩子的结果行
	 * @param array<string, mixed>             $args 经过 pre_query 钩子的查询参数
	 * @return array<int, array<string, mixed>> 最终返回的结果行
	 */
	protected function afterQuery( array $rows, array $args ): array {
		return $rows;
	}

	/**
	 * 取回未经结果钩子过滤的结果行；默认用单条 SQL 完成。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return array<int, array<string, mixed>> 原始查询结果
	 */
	protected function execute( array $args ): array {
		$clauses = $this->makeClauses( $args );

		return $this->runClauses( $clauses, $args );
	}

	/**
	 * 组装并过滤 SQL 子句；子类做两步查询时共用这份结果。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return array<string, string> 经过 clauses 钩子的 join / where / groupby / orderby / limit
	 */
	protected function makeClauses( array $args ): array {
		if ( ! isset( $args['orderby'] ) ) {
			$args['orderby'] = $this->bindings->orderColumns[0];
		}

		$extra = $this->objectClauses( $args );
		$where = $this->whereString( $args );

		if ( $extra['where'] !== '' ) {
			$where = $where === '' ? $extra['where'] : $where . ' AND ' . $extra['where'];
		}

		$clauses = array(
			'join'    => $extra['join'],
			'where'   => $where,
			'groupby' => $extra['groupby'],
			'orderby' => $this->order->build( $args ),
			'limit'   => $this->limit( $args ),
		);

		return apply_filters( $this->hooks()['clauses'], $clauses, $args );
	}

	/**
	 * 用给定子句执行查询，触发 request 钩子后返回原始结果行。
	 *
	 * results 钩子由 query() 在所有取行路径之后统一触发。
	 *
	 * @param array<string, string> $clauses SQL 子句
	 * @param array<string, mixed>  $args    查询参数
	 * @return array<int, array<string, mixed>> 原始查询结果
	 */
	protected function runClauses( array $clauses, array $args ): array {
		$sql = $this->buildSql( $clauses );
		$sql = apply_filters( $this->hooks()['request'], $sql, $args );

		return $this->wpdb->get_results( $sql, ARRAY_A );
	}

	/**
	 * 由子类提供当前对象类型的绑定；只使用 $wpdb 与常量，不依赖子类实例属性。
	 *
	 * @param Wpdb $wpdb 当前域名的 $wpdb 兼容实例
	 * @return QueryBindings 表名、主键、外键与字段白名单
	 */
	abstract protected function makeBindings( Wpdb $wpdb ): QueryBindings;

	/**
	 * 由子类提供四个过滤器的标签。
	 *
	 * @return array{pre_query: string, clauses: string, request: string, results: string} pre_query / clauses / request / results 钩子名
	 */
	abstract protected function hooks(): array;

	/**
	 * 由子类收集字段与对象专属条件的 WHERE 片段。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return array<int, string> 已转义的条件片段
	 */
	abstract protected function where( array $args ): array;

	/**
	 * 对象专属的 JOIN / WHERE / GROUP BY 片段；默认没有附加片段。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return array{join: string, where: string, groupby: string} 附加到主查询的片段
	 */
	protected function objectClauses( array $args ): array {
		return array( 'join' => '', 'where' => '', 'groupby' => '' );
	}

	/**
	 * meta_query / date_query 的公共 WHERE 片段。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return array<int, string> 已转义的条件片段
	 */
	protected function commonWhere( array $args ): array {
		$where = array();
		$meta  = $this->meta->build( $args['meta_query'] ?? array() );
		$date  = $this->date->build( $args['date_query'] ?? array() );

		if ( $meta !== null ) {
			$where[] = $meta;
		}

		if ( $date !== null ) {
			$where[] = $date;
		}

		return $where;
	}

	/**
	 * 把条件片段拼成 WHERE 子句字符串。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return string WHERE 子句；无条件时为空字符串
	 */
	private function whereString( array $args ): string {
		$where = $this->where( $args );

		return $where === array() ? '' : implode( ' AND ', $where );
	}

	/**
	 * 计算 LIMIT 片段；posts_per_page 为 -1 时不限制行数。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return string LIMIT 片段，不分页时为空字符串
	 */
	protected function limit( array $args ): string {
		$perPage = (int) $args['posts_per_page'];

		if ( $perPage === -1 ) {
			return '';
		}

		if ( $perPage < 1 ) {
			throw new InvalidArgumentException( 'posts_per_page 必须为正整数或 -1' );
		}

		$offset = $args['offset'];

		if ( $offset === null ) {
			$paged = (int) $args['paged'];

			if ( $paged < 1 ) {
				throw new InvalidArgumentException( 'paged 必须为正整数' );
			}

			$offset = ( $paged - 1 ) * $perPage;
		}

		$offset = (int) $offset;

		if ( $offset < 0 ) {
			throw new InvalidArgumentException( 'offset 不能为负数' );
		}

		return 'LIMIT ' . $perPage . ' OFFSET ' . $offset;
	}

	/**
	 * SELECT 的输出列；默认取全表列，含敏感列的表在子类收窄为白名单。
	 *
	 * @return string SELECT 与 FROM 之间的列表达式
	 */
	protected function selectColumns(): string {
		return $this->bindings->table . '.*';
	}

	/**
	 * 按子句拼出完整 SELECT；子句顺序固定，钩子可替换任意片段。
	 *
	 * @param array<string, string> $clauses join / where / groupby / orderby / limit
	 * @param ?string               $columns 指定 SELECT 列，null 时用 selectColumns()
	 * @return string 完整 SELECT 语句
	 */
	protected function buildSql( array $clauses, ?string $columns = null ): string {
		$table   = $this->bindings->table;
		$columns = $columns ?? $this->selectColumns();
		$sql     = 'SELECT ' . $columns . ' FROM ' . $table;

		if ( $clauses['join'] !== '' ) {
			$sql .= ' ' . $clauses['join'];
		}

		if ( $clauses['where'] !== '' ) {
			$sql .= ' WHERE ' . $clauses['where'];
		}

		if ( $clauses['groupby'] !== '' ) {
			$sql .= ' GROUP BY ' . $clauses['groupby'];
		}

		if ( $clauses['orderby'] !== '' ) {
			$sql .= ' ORDER BY ' . $clauses['orderby'];
		}

		if ( $clauses['limit'] !== '' ) {
			$sql .= ' ' . $clauses['limit'];
		}

		return $sql;
	}
}
