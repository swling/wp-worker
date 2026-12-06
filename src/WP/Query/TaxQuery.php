<?php
declare( strict_types=1 );

namespace App\WP\Query;

use App\WP\DB\Wpdb;
use InvalidArgumentException;

/**
 * tax_query 参数：独立生成分类相关的 WHERE 条件，不修改主查询的字段与排序逻辑。
 *
 * 精简范围：支持 relation、taxonomy、field、terms、operator；
 * field 支持 term_id / term_taxonomy_id / slug / name，operator 支持 IN / NOT IN /
 * AND / EXISTS / NOT EXISTS。层级关系（include_children）不在本类范围内，
 * 需要包含子项时由调用方自行展开 terms。
 *
 * 每个条款用 EXISTS 子查询表达，避免 JOIN 造成 posts 行重复，也省掉 GROUP BY。
 */
final class TaxQuery {
	/** @var array<int, string> */
	private const FIELDS = array( 'term_id', 'term_taxonomy_id', 'slug', 'name' );

	/** @var array<int, string> */
	private const OPERATORS = array( 'IN', 'NOT IN', 'AND', 'EXISTS', 'NOT EXISTS' );

	/** @var array<int, string> */
	private const RELATIONS = array( 'AND', 'OR' );

	private readonly Wpdb $wpdb;

	/**
	 * @param Wpdb $wpdb 当前域名的 $wpdb 兼容实例，用于取表名与转义值
	 */
	public function __construct( Wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * 把 tax_query 参数变成一个 WHERE 条件；参数为空时返回 null。
	 *
	 * @param array<string, mixed> $taxQuery WP_Query 风格的 tax_query
	 * @return ?string 已转义的条件片段，无有效条款时为 null
	 */
	public function build( array $taxQuery ): ?string {
		if ( $taxQuery === array() ) {
			return null;
		}

		$relation = strtoupper( (string) ( $taxQuery['relation'] ?? 'AND' ) );

		if ( ! in_array( $relation, static::RELATIONS, true ) ) {
			throw new InvalidArgumentException( 'tax_query 的 relation 只能是 AND 或 OR' );
		}

		$conditions = array();

		foreach ( $taxQuery as $key => $clause ) {
			if ( $key === 'relation' ) {
				continue;
			}

			if ( ! is_array( $clause ) ) {
				throw new InvalidArgumentException( 'tax_query 的条款必须是数组' );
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
	 * @param array<string, mixed> $clause 单个 tax_query 条款
	 * @return string 已转义的条件片段
	 */
	private function buildClause( array $clause ): string {
		$taxonomy = $clause['taxonomy'] ?? '';

		if ( ! is_string( $taxonomy ) ) {
			throw new InvalidArgumentException( 'tax_query 的 taxonomy 必须是字符串' );
		}

		if ( $taxonomy === '' ) {
			throw new InvalidArgumentException( 'tax_query 的 taxonomy 不能为空' );
		}

		$field = $clause['field'] ?? 'term_id';

		if ( ! is_string( $field ) ) {
			throw new InvalidArgumentException( 'tax_query 的 field 必须是字符串' );
		}

		if ( ! in_array( $field, static::FIELDS, true ) ) {
			throw new InvalidArgumentException( 'tax_query 的 field 不在允许范围内' );
		}

		$operator = strtoupper( (string) ( $clause['operator'] ?? 'IN' ) );

		if ( ! in_array( $operator, static::OPERATORS, true ) ) {
			throw new InvalidArgumentException( 'tax_query 的 operator 不在允许范围内' );
		}

		$terms = $clause['terms'] ?? array();
		$terms = is_array( $terms ) ? array_values( $terms ) : array( $terms );

		if ( $operator === 'EXISTS' ) {
			return 'EXISTS ( ' . $this->subquery( $taxonomy, $field, array() ) . ' )';
		}

		if ( $operator === 'NOT EXISTS' ) {
			return 'NOT EXISTS ( ' . $this->subquery( $taxonomy, $field, array() ) . ' )';
		}

		if ( $terms === array() ) {
			return $operator === 'NOT IN' ? '1 = 1' : '1 = 0';
		}

		if ( $operator === 'AND' ) {
			return $this->andCondition( $taxonomy, $field, $terms );
		}

		$subquery = $this->subquery( $taxonomy, $field, $terms );

		return $operator === 'NOT IN' ? 'NOT EXISTS ( ' . $subquery . ' )' : 'EXISTS ( ' . $subquery . ' )';
	}

	/**
	 * AND 运算：每个 term 各要求一条 EXISTS 子查询。
	 *
	 * @param string              $taxonomy 分类法名
	 * @param string              $field    匹配字段
	 * @param array<int, mixed>   $terms    待匹配项
	 * @return string 已转义的条件片段
	 */
	private function andCondition( string $taxonomy, string $field, array $terms ): string {
		$conditions = array();

		foreach ( $terms as $term ) {
			$conditions[] = 'EXISTS ( ' . $this->subquery( $taxonomy, $field, array( $term ) ) . ' )';
		}

		return '( ' . implode( ' AND ', $conditions ) . ' )';
	}

	/**
	 * 生成一条关联表子查询，外层 posts 行通过 object_id 关联。
	 *
	 * @param string              $taxonomy 分类法名
	 * @param string              $field    匹配字段
	 * @param array<int, mixed>   $terms    待匹配项；空数组表示只按 taxonomy 匹配
	 * @return string 已转义的 SELECT 子查询
	 */
	private function subquery( string $taxonomy, string $field, array $terms ): string {
		$sql = 'SELECT 1 FROM ' . $this->wpdb->term_relationships . ' tr'
			. ' INNER JOIN ' . $this->wpdb->term_taxonomy . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id';

		if ( in_array( $field, array( 'slug', 'name' ), true ) ) {
			$sql .= ' INNER JOIN ' . $this->wpdb->terms . ' t ON t.term_id = tt.term_id';
		}

		$where  = array( 'tr.object_id = ' . $this->wpdb->posts . '.ID', 'tt.taxonomy = %s' );
		$values = array( $taxonomy );

		if ( $terms !== array() ) {
			$numeric = in_array( $field, array( 'term_id', 'term_taxonomy_id' ), true );

			foreach ( $terms as $term ) {
				if ( ! is_scalar( $term ) ) {
					throw new InvalidArgumentException( 'tax_query 的 terms 必须是标量数组' );
				}
			}

			$placeholder = $numeric ? '%d' : '%s';
			$terms       = $numeric ? array_map( 'intval', $terms ) : $terms;
			$holders     = implode( ', ', array_fill( 0, count( $terms ), $placeholder ) );

			$where[] = $this->termColumn( $field ) . ' IN (' . $holders . ')';
			$values  = array_merge( $values, $terms );
		}

		$sql .= ' WHERE ' . implode( ' AND ', $where );

		return $this->wpdb->prepare( $sql, $values ) ?? '';
	}

	/**
	 * field 参数与子查询列的对应关系。
	 *
	 * @param string $field 匹配字段
	 * @return string 带别名的表列名
	 */
	private function termColumn( string $field ): string {
		return match ( $field ) {
			'slug'             => 't.slug',
			'name'             => 't.name',
			'term_taxonomy_id' => 'tt.term_taxonomy_id',
			default            => 'tt.term_id',
		};
	}
}
