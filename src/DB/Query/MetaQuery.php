<?php
declare( strict_types=1 );

namespace App\DB\Query;

use App\DB\Table\Wpdb;
use InvalidArgumentException;

/**
 * meta_query 参数：独立生成 meta 表相关的 WHERE 条件。
 *
 * 参数格式：
 *   array(
 *     'relation' => 'AND',
 *     array( 'key' => 'color', 'value' => array( 'blue', 'red' ), 'compare' => 'IN' ),
 *     array( 'key' => 'price', 'value' => 100, 'compare' => '<', 'type' => 'NUMERIC' ),
 *   )
 * relation 取 AND（默认）/ OR，连接多个条款；key 必填；value 在 IN / NOT IN 时传数组、
 * 其余传标量，EXISTS / NOT EXISTS 不需要；compare 取 =（默认）/ != / > / >= / < / <= /
 * LIKE / NOT LIKE / IN / NOT IN / EXISTS / NOT EXISTS；type 取 CHAR（默认）/ NUMERIC。
 * 条款不嵌套。
 *
 * 表名与关联字段由 QueryBindings 传入，posts / users / comments 共用本类。
 * 每个条款用 EXISTS 子查询表达，避免 JOIN 造成主表行重复，也省掉 GROUP BY。
 */
final class MetaQuery {
	/** @var array<int, string> */
	private const COMPARES = array( '=', '!=', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'EXISTS', 'NOT EXISTS' );

	/** @var array<int, string> */
	private const TYPES = array( 'CHAR', 'NUMERIC' );

	/** @var array<int, string> */
	private const RELATIONS = array( 'AND', 'OR' );

	private readonly Wpdb $wpdb;

	private readonly QueryBindings $bindings;

	/**
	 * @param Wpdb          $wpdb     当前域名的 $wpdb 兼容实例，用于转义值
	 * @param QueryBindings $bindings 表名与关联字段绑定
	 */
	public function __construct( Wpdb $wpdb, QueryBindings $bindings ) {
		$this->wpdb     = $wpdb;
		$this->bindings = $bindings;
	}

	/**
	 * 把 meta_query 参数变成一个 WHERE 条件；参数为空时返回 null。
	 *
	 * @param array<string, mixed> $metaQuery WP_Query 风格的 meta_query
	 * @return ?string 已转义的条件片段，无有效条款时为 null
	 */
	public function build( array $metaQuery ): ?string {
		if ( $metaQuery === array() ) {
			return null;
		}

		$relation = strtoupper( (string) ( $metaQuery['relation'] ?? 'AND' ) );

		if ( ! in_array( $relation, static::RELATIONS, true ) ) {
			throw new InvalidArgumentException( 'meta_query 的 relation 只能是 AND 或 OR' );
		}

		$conditions = array();

		foreach ( $metaQuery as $key => $clause ) {
			if ( $key === 'relation' ) {
				continue;
			}

			if ( ! is_array( $clause ) ) {
				throw new InvalidArgumentException( 'meta_query 的条款必须是数组' );
			}

			$conditions[] = $this->buildClause( $clause );
		}

		if ( $conditions === array() ) {
			return null;
		}

		return '( ' . implode( ' ' . $relation . ' ', $conditions ) . ' )';
	}

	/**
	 * 生成单个条款的条件。
	 *
	 * @param array<string, mixed> $clause 单个 meta_query 条款
	 * @return string 已转义的条件片段
	 */
	private function buildClause( array $clause ): string {
		$key = $clause['key'] ?? '';

		if ( ! is_string( $key ) ) {
			throw new InvalidArgumentException( 'meta_query 的 key 必须是字符串' );
		}

		if ( $key === '' ) {
			throw new InvalidArgumentException( 'meta_query 的 key 不能为空' );
		}

		$compare = strtoupper( (string) ( $clause['compare'] ?? '=' ) );

		if ( ! in_array( $compare, static::COMPARES, true ) ) {
			throw new InvalidArgumentException( 'meta_query 的 compare 不在允许范围内' );
		}

		$type = strtoupper( (string) ( $clause['type'] ?? 'CHAR' ) );

		if ( ! in_array( $type, static::TYPES, true ) ) {
			throw new InvalidArgumentException( 'meta_query 的 type 不在允许范围内' );
		}

		if ( $compare === 'EXISTS' ) {
			return 'EXISTS ( ' . $this->baseSubquery( $key ) . ' )';
		}

		if ( $compare === 'NOT EXISTS' ) {
			return 'NOT EXISTS ( ' . $this->baseSubquery( $key ) . ' )';
		}

		$value = $clause['value'] ?? null;

		if ( in_array( $compare, array( 'IN', 'NOT IN' ), true ) ) {
			return $this->listCondition( $key, $compare, $value, $type );
		}

		$subquery = $this->scalarSubquery( $key, $compare, $value, $type );

		return 'EXISTS ( ' . $subquery . ' )';
	}

	/**
	 * IN / NOT IN 条件；空值数组按 WP_Query 语义处理。
	 *
	 * @param string $key     meta_key
	 * @param string $compare IN 或 NOT IN
	 * @param mixed  $value   候选值数组
	 * @param string $type    CHAR 或 NUMERIC
	 * @return string 已转义的条件片段
	 */
	private function listCondition( string $key, string $compare, mixed $value, string $type ): string {
		$values = is_array( $value ) ? array_values( $value ) : array( $value );

		if ( $values === array() ) {
			return $compare === 'NOT IN' ? '1 = 1' : '1 = 0';
		}

		$subquery = $this->listSubquery( $key, $values, $type );

		return $compare === 'NOT IN' ? 'NOT EXISTS ( ' . $subquery . ' )' : 'EXISTS ( ' . $subquery . ' )';
	}

	/**
	 * 子查询公共部分：按外键关联外层对象行并匹配 meta_key。
	 *
	 * @param string $key meta_key
	 * @return string 已转义的 SELECT 子查询
	 */
	private function baseSubquery( string $key ): string {
		$sql = 'SELECT 1 FROM ' . $this->bindings->metaTable . ' pm'
			. ' WHERE pm.' . $this->bindings->foreignKey . ' = ' . $this->bindings->table . '.' . $this->bindings->primaryKey
			. ' AND pm.meta_key = %s';

		return $this->wpdb->prepare( $sql, $key ) ?? '';
	}

	/**
	 * meta_value 的比较列；NUMERIC 按数值转换。
	 *
	 * @param string $type CHAR 或 NUMERIC
	 * @return string 用于比较的 SQL 表达式
	 */
	private function valueColumn( string $type ): string {
		if ( $type === 'NUMERIC' ) {
			return 'CAST( pm.meta_value AS DECIMAL(20,6) )';
		}

		return 'pm.meta_value';
	}

	/**
	 * 标量比较子查询。
	 *
	 * @param string $key     meta_key
	 * @param string $compare 比较运算符
	 * @param mixed  $value   比较值
	 * @param string $type    CHAR 或 NUMERIC
	 * @return string 已转义的 SELECT 子查询
	 */
	private function scalarSubquery( string $key, string $compare, mixed $value, string $type ): string {
		$base   = $this->baseSubquery( $key );
		$column = $this->valueColumn( $type );

		if ( in_array( $compare, array( 'LIKE', 'NOT LIKE' ), true ) ) {
			$like      = '%' . $this->wpdb->esc_like( (string) $value ) . '%';
			$condition = $column . ' ' . $compare . ' %s ESCAPE %s';

			return $base . ' AND ' . ( $this->wpdb->prepare( $condition, array( $like, '\\' ) ) ?? '' );
		}

		$placeholder = $type === 'NUMERIC' ? '%f' : '%s';
		$prepared    = $type === 'NUMERIC'
			? $this->wpdb->prepare( $column . ' ' . $compare . ' ' . $placeholder, (float) $value )
			: $this->wpdb->prepare( $column . ' ' . $compare . ' ' . $placeholder, (string) $value );

		return $base . ' AND ' . ( $prepared ?? '' );
	}

	/**
	 * IN 子查询。
	 *
	 * @param string              $key    meta_key
	 * @param array<int, mixed>   $values 候选值
	 * @param string              $type   CHAR 或 NUMERIC
	 * @return string 已转义的 SELECT 子查询
	 */
	private function listSubquery( string $key, array $values, string $type ): string {
		$base = $this->baseSubquery( $key );

		foreach ( $values as $value ) {
			if ( ! is_scalar( $value ) ) {
				throw new InvalidArgumentException( 'meta_query 的 value 必须是标量数组' );
			}
		}

		$placeholder = $type === 'NUMERIC' ? '%f' : '%s';

		if ( $type === 'NUMERIC' ) {
			$values = array_map( 'floatval', $values );
		}

		$holders   = implode( ', ', array_fill( 0, count( $values ), $placeholder ) );
		$condition = $this->valueColumn( $type ) . ' IN (' . $holders . ')';

		return $base . ' AND ' . ( $this->wpdb->prepare( $condition, $values ) ?? '' );
	}
}
