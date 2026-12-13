<?php
declare( strict_types=1 );

namespace App\DB\Query;

use App\DB\Table\Wpdb;
use InvalidArgumentException;
use LogicException;
use function apply_filters;

/**
 * 查询编排基类：统一默认值合并、分页、SQL 拼装与钩子触发。
 *
 * 子类只提供对象绑定、钩子名与自己的 WHERE 条件；排序、meta_query、date_query
 * 由基类统一处理，查询结果行执行后交给子类的 results 钩子。pre_query 在执行前
 * 把合并默认值后的参数交给钩子改写；规整后的最终参数存为实例属性，供下游各环节直接读取。
 * posts / users / comments 的编排类共用这份逻辑。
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

	/** @var array<string, mixed> 合并默认值、经 parseArgs() 规整并由 pre_query 钩子改写后的最终参数 */
	protected array $args = array();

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
	 * 合并默认参数、规整、跑 pre_query，再用最终参数执行查询：等于 resolveArgs()
	 * 后紧接 queryResolved()。无缓存的直接查询用本方法；需要算键的调用方应拆开两步，
	 * 先用 resolveArgs() 拿到最终参数算键，再用 queryResolved() 执行。
	 *
	 * 最终参数存于 $args，下游各环节直接读取，不再层层传递。
	 * 子类通过 execute() 提供取行方式（含两步查询），不再自行触发结果钩子。
	 *
	 * @param array<string, mixed> $args 查询参数
	 * @return array<int, array<string, mixed>> 查询结果；无匹配时为空数组
	 */
	public function query( array $args = array() ): array {
		return $this->queryResolved( $this->resolveArgs( $args ) );
	}

	/**
	 * 合并默认值、规整参数并跑 pre_query 钩子，得到本次查询的最终参数。
	 *
	 * 计算缓存键的调用方先调用本方法，再用返回的最终参数算键；loader 用同一份参数
	 * 调 queryResolved()，钩子改写（含读取请求状态的改写）因此自动进键。
	 * 本方法与 queryResolved() 配对，pre_query 每次查询只跑一次。
	 *
	 * @param array<string, mixed> $args 查询参数
	 * @return array<string, mixed> 经规整与 pre_query 改写后的最终参数
	 */
	public function resolveArgs( array $args ): array {
		$this->args = array_merge( static::DEFAULT_ARGS, $args );
		$this->parseArgs();

		$filtered = apply_filters( $this->hooks()['pre_query'], $this->args );

		if ( ! is_array( $filtered ) ) {
			throw new InvalidArgumentException( '查询参数钩子必须返回数组' );
		}

		return $this->args = $filtered;
	}

	/**
	 * 用已解析的最终参数执行取行、results 钩子与关联数据预热。
	 *
	 * 不再跑默认值合并与 pre_query：调用方应传 resolveArgs() 的返回值，
	 * 保证算键用的参数与真正查询用的参数完全一致。
	 *
	 * @param array<string, mixed> $resolvedArgs resolveArgs() 返回的最终参数
	 * @return array<int, array<string, mixed>> 查询结果；无匹配时为空数组
	 */
	public function queryResolved( array $resolvedArgs ): array {
		$this->args = $resolvedArgs;

		$rows = $this->execute();
		$rows = apply_filters( $this->hooks()['results'], $rows, $this->args );

		return $this->afterQuery( $rows );
	}

	/**
	 * 原地规整 $args；在默认值合并之后、pre_query 钩子之前调用。
	 *
	 * 基类默认不做处理，子类直接改写自己负责的键。pre_query 钩子及下游各环节看到的都是规整后的参数，
	 * 钩子写入的值按最终形态使用，不再二次规整。
	 *
	 * @return void
	 */
	protected function parseArgs(): void {}

	/**
	 * 结果钩子之后的扩展点：子类按最终参数预热关联数据。
	 *
	 * @param array<int, array<string, mixed>> $rows 经过 results 钩子的结果行
	 * @return array<int, array<string, mixed>> 最终返回的结果行
	 */
	protected function afterQuery( array $rows ): array {
		return $rows;
	}

	/**
	 * 取回未经结果钩子过滤的结果行；默认用单条 SQL 完成。
	 *
	 * @return array<int, array<string, mixed>> 原始查询结果
	 */
	protected function execute(): array {
		$clauses = $this->makeClauses();

		return $this->runClauses( $clauses );
	}

	/**
	 * 组装并过滤 SQL 子句；子类做两步查询时共用这份结果。
	 *
	 * @return array<string, string> 经过 clauses 钩子的 join / where / groupby / orderby / limit
	 */
	protected function makeClauses(): array {
		if ( ! isset( $this->args['orderby'] ) ) {
			$this->args['orderby'] = $this->bindings->orderColumns[0];
		}

		$extra = $this->objectClauses();
		$where = $this->whereString();

		if ( $extra['where'] !== '' ) {
			$where = $where === '' ? $extra['where'] : $where . ' AND ' . $extra['where'];
		}

		$clauses = array(
			'join'    => $extra['join'],
			'where'   => $where,
			'groupby' => $extra['groupby'],
			'orderby' => $this->order->build( $this->args ),
			'limit'   => $this->limit(),
		);

		return apply_filters( $this->hooks()['clauses'], $clauses, $this->args );
	}

	/**
	 * 用给定子句执行查询，触发 request 钩子后返回原始结果行。
	 *
	 * results 钩子由 query() 在所有取行路径之后统一触发。
	 *
	 * @param array<string, string> $clauses SQL 子句
	 * @return array<int, array<string, mixed>> 原始查询结果
	 */
	protected function runClauses( array $clauses ): array {
		$sql = $this->buildSql( $clauses );
		$sql = apply_filters( $this->hooks()['request'], $sql, $this->args );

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
	 * @return array<int, string> 已转义的条件片段
	 */
	abstract protected function where(): array;

	/**
	 * 对象专属的 JOIN / WHERE / GROUP BY 片段；默认没有附加片段。
	 *
	 * @return array{join: string, where: string, groupby: string} 附加到主查询的片段
	 */
	protected function objectClauses(): array {
		return array( 'join' => '', 'where' => '', 'groupby' => '' );
	}

	/**
	 * meta_query / date_query 的公共 WHERE 片段。
	 *
	 * @return array<int, string> 已转义的条件片段
	 */
	protected function commonWhere(): array {
		$where = array();
		$meta  = $this->meta->build( $this->args['meta_query'] ?? array() );
		$date  = $this->date->build( $this->args['date_query'] ?? array() );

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
	 * @return string WHERE 子句；无条件时为空字符串
	 */
	private function whereString(): string {
		$where = $this->where();

		return $where === array() ? '' : implode( ' AND ', $where );
	}

	/**
	 * 计算 LIMIT 片段；posts_per_page 为 -1 时不限制行数。
	 *
	 * @return string LIMIT 片段，不分页时为空字符串
	 */
	protected function limit(): string {
		$perPage = (int) $this->args['posts_per_page'];

		if ( $perPage === -1 ) {
			return '';
		}

		if ( $perPage < 1 ) {
			throw new InvalidArgumentException( 'posts_per_page 必须为正整数或 -1' );
		}

		$offset = $this->args['offset'];

		if ( $offset === null ) {
			$paged = (int) $this->args['paged'];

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
