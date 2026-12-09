<?php
declare( strict_types=1 );

namespace App\DB\Query;

use App\DB\Table\Wpdb;
use InvalidArgumentException;

/**
 * tax_query 参数：生成分类相关的 JOIN / WHERE / GROUP BY 片段。
 *
 * 参数格式：
 *   array(
 *     'relation' => 'AND',
 *     array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => array( 'news' ) ),
 *     array( 'taxonomy' => 'post_tag', 'operator' => 'NOT EXISTS' ),
 *   )
 * relation 取 AND（默认）/ OR，连接多个条款；taxonomy 必填；field 取 term_id（默认）/
 * term_taxonomy_id / slug / name；terms 为单个值或数组，IN / NOT IN / AND 必填；
 * operator 取 IN（默认）/ NOT IN / AND / EXISTS / NOT EXISTS。条款不嵌套。
 * 层级关系（include_children）不在本类范围内，需要包含子项时由调用方自行展开 terms。
 *
 * IN 按 WP_Query 的方式生成：先把 terms 解析成 term_taxonomy_id，再 LEFT JOIN
 * term_relationships 用索引列过滤，最后按主键分组去重。其余 operator 仍用子查询，
 * 不产生重复行。
 */
final class TaxQuery {
	/** @var array<int, string> */
	private const FIELDS = array( 'term_id', 'term_taxonomy_id', 'slug', 'name' );

	/** @var array<int, string> */
	private const OPERATORS = array( 'IN', 'NOT IN', 'AND', 'EXISTS', 'NOT EXISTS' );

	/** @var array<int, string> */
	private const RELATIONS = array( 'AND', 'OR' );

	private readonly Wpdb $wpdb;

	private readonly QueryBindings $bindings;

	private int $aliasIndex = 0;

	/**
	 * @param Wpdb          $wpdb     当前域名的 $wpdb 兼容实例，用于取表名与转义值
	 * @param QueryBindings $bindings 主表及主键绑定，用于拼 JOIN 与 GROUP BY
	 */
	public function __construct( Wpdb $wpdb, QueryBindings $bindings ) {
		$this->wpdb     = $wpdb;
		$this->bindings = $bindings;
	}

	/**
	 * 把 tax_query 参数变成 SQL 片段；参数为空时返回 null。
	 *
	 * @param array<string, mixed> $taxQuery WP_Query 风格的 tax_query
	 * @return ?array{join: string, where: string, groupby: string} 已转义的 JOIN / WHERE / GROUP BY，无有效条款时为 null
	 */
	public function build( array $taxQuery ): ?array {
		if ( $taxQuery === array() ) {
			return null;
		}

		$this->aliasIndex = 0;

		$relation = strtoupper( (string) ( $taxQuery['relation'] ?? 'AND' ) );

		if ( ! in_array( $relation, static::RELATIONS, true ) ) {
			throw new InvalidArgumentException( 'tax_query 的 relation 只能是 AND 或 OR' );
		}

		$joins       = array();
		$conditions  = array();
		$sharedAlias = null;

		foreach ( $taxQuery as $key => $clause ) {
			if ( $key === 'relation' ) {
				continue;
			}

			if ( ! is_array( $clause ) ) {
				throw new InvalidArgumentException( 'tax_query 的条款必须是数组' );
			}

			$built = $this->buildClause( $clause, $relation, $sharedAlias );

			if ( $built['join'] !== '' ) {
				$joins[] = $built['join'];
			}

			if ( $built['where'] !== '' ) {
				$conditions[] = $built['where'];
			}
		}

		if ( $conditions === array() ) {
			return null;
		}

		$where = $conditions[0];

		if ( count( $conditions ) > 1 ) {
			$where = '( ' . implode( ' ' . $relation . ' ', $conditions ) . ' )';
		}

		return array(
			'join'    => implode( ' ', array_unique( $joins ) ),
			'where'   => $where,
			'groupby' => $joins === array() ? '' : $this->bindings->table . '.' . $this->bindings->primaryKey,
		);
	}

	/**
	 * 生成单个条款的 SQL 片段。
	 *
	 * @param array<string, mixed> $clause      单个 tax_query 条款
	 * @param string               $relation    条款间关系，AND 或 OR
	 * @param ?string              $sharedAlias OR 关系下可共用的 term_relationships 别名，按引用更新
	 * @return array{join: string, where: string} 该条款的 JOIN 与 WHERE 片段
	 */
	private function buildClause( array $clause, string $relation, ?string &$sharedAlias ): array {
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

		if ( $operator === 'EXISTS' || $operator === 'NOT EXISTS' ) {
			$prefix = $operator === 'NOT EXISTS' ? 'NOT EXISTS ( ' : 'EXISTS ( ';

			return array( 'join' => '', 'where' => $prefix . $this->existsSubquery( $taxonomy ) . ' )' );
		}

		foreach ( $terms as $term ) {
			if ( ! is_scalar( $term ) ) {
				throw new InvalidArgumentException( 'tax_query 的 terms 必须是标量数组' );
			}
		}

		if ( $terms === array() ) {
			$where = $operator === 'IN' ? '1 = 0' : '1 = 1';

			return array( 'join' => '', 'where' => $where );
		}

		if ( $operator === 'IN' ) {
			return $this->inClause( $taxonomy, $field, $terms, $relation, $sharedAlias );
		}

		$ids = $this->resolveTermTaxonomyIds( $taxonomy, $field, $terms );

		if ( $operator === 'NOT IN' ) {
			return $this->notInClause( $ids );
		}

		return $this->andClause( $ids, count( array_unique( $terms ) ) );
	}

	/**
	 * IN 条款：用 term_taxonomy_id 索引列关联，JOIN 产生的重复行由 GROUP BY 去掉。
	 *
	 * @param string              $taxonomy    分类法名
	 * @param string              $field       匹配字段
	 * @param array<int, mixed>   $terms       待匹配项
	 * @param string              $relation    条款间关系，AND 或 OR
	 * @param ?string             $sharedAlias OR 关系下可共用的别名，按引用更新
	 * @return array{join: string, where: string} 该条款的 JOIN 与 WHERE 片段
	 */
	private function inClause( string $taxonomy, string $field, array $terms, string $relation, ?string &$sharedAlias ): array {
		$ids = $this->resolveTermTaxonomyIds( $taxonomy, $field, $terms );

		if ( $ids === array() ) {
			return array( 'join' => '', 'where' => '1 = 0' );
		}

		$alias = null;

		if ( $relation === 'OR' ) {
			$alias = $sharedAlias;
		}

		if ( $alias === null ) {
			$alias = $this->nextAlias();

			if ( $relation === 'OR' ) {
				$sharedAlias = $alias;
			}
		}

		$join = 'LEFT JOIN ' . $this->wpdb->term_relationships;

		if ( $alias !== $this->wpdb->term_relationships ) {
			$join .= ' AS ' . $alias;
		}

		$join .= ' ON ' . $this->bindings->table . '.' . $this->bindings->primaryKey . ' = ' . $alias . '.object_id';

		return array(
			'join'  => $join,
			'where' => $alias . '.term_taxonomy_id IN (' . implode( ', ', $ids ) . ')',
		);
	}

	/**
	 * NOT IN 条款：用未关联的子查询排除命中对象。
	 *
	 * @param array<int, int> $ids 已解析的 term_taxonomy_id 列表
	 * @return array{join: string, where: string} 该条款的 JOIN 与 WHERE 片段
	 */
	private function notInClause( array $ids ): array {
		if ( $ids === array() ) {
			return array( 'join' => '', 'where' => '1 = 1' );
		}

		$where = $this->bindings->table . '.' . $this->bindings->primaryKey . ' NOT IN ('
			. ' SELECT object_id FROM ' . $this->wpdb->term_relationships
			. ' WHERE term_taxonomy_id IN (' . implode( ', ', $ids ) . ') )';

		return array( 'join' => '', 'where' => $where );
	}

	/**
	 * AND 条款：对象命中的 term_taxonomy_id 数量必须等于请求的 term 数。
	 *
	 * @param array<int, int> $ids      已解析的 term_taxonomy_id 列表
	 * @param int             $expected 请求中的 term 数量
	 * @return array{join: string, where: string} 该条款的 JOIN 与 WHERE 片段
	 */
	private function andClause( array $ids, int $expected ): array {
		if ( $ids === array() ) {
			return array( 'join' => '', 'where' => '1 = 0' );
		}

		$where = '( SELECT COUNT(1) FROM ' . $this->wpdb->term_relationships
			. ' WHERE object_id = ' . $this->bindings->table . '.' . $this->bindings->primaryKey
			. ' AND term_taxonomy_id IN (' . implode( ', ', $ids ) . ') ) = ' . $expected;

		return array( 'join' => '', 'where' => $where );
	}

	/**
	 * EXISTS / NOT EXISTS 条款使用的子查询，只按 taxonomy 判断有无关联项。
	 *
	 * @param string $taxonomy 分类法名
	 * @return string 已转义的 SELECT 子查询
	 */
	private function existsSubquery( string $taxonomy ): string {
		$sql = 'SELECT 1 FROM ' . $this->wpdb->term_relationships . ' tr'
			. ' INNER JOIN ' . $this->wpdb->term_taxonomy . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id'
			. ' WHERE tr.object_id = ' . $this->bindings->table . '.' . $this->bindings->primaryKey
			. ' AND tt.taxonomy = %s';

		return $this->wpdb->prepare( $sql, array( $taxonomy ) ) ?? '';
	}

	/**
	 * 按 taxonomy 把各种 field 的 terms 解析成 term_taxonomy_id。
	 *
	 * @param string            $taxonomy 分类法名
	 * @param string            $field    匹配字段
	 * @param array<int, mixed> $terms    待匹配项
	 * @return array<int, int> 已去重的 term_taxonomy_id 列表
	 */
	private function resolveTermTaxonomyIds( string $taxonomy, string $field, array $terms ): array {
		$numeric = in_array( $field, array( 'term_id', 'term_taxonomy_id' ), true );
		$values  = $numeric ? array_map( 'intval', $terms ) : array_map( 'strval', $terms );
		$holders = implode( ', ', array_fill( 0, count( $values ), $numeric ? '%d' : '%s' ) );

		$sql = 'SELECT tt.term_taxonomy_id FROM ' . $this->wpdb->term_taxonomy . ' tt';

		if ( $field === 'slug' || $field === 'name' ) {
			$sql .= ' INNER JOIN ' . $this->wpdb->terms . ' t ON t.term_id = tt.term_id';
		}

		$column = match ( $field ) {
			'slug'             => 't.slug',
			'name'             => 't.name',
			'term_taxonomy_id' => 'tt.term_taxonomy_id',
			default            => 'tt.term_id',
		};

		$sql .= ' WHERE tt.taxonomy = %s AND ' . $column . ' IN (' . $holders . ')';
		$sql = $this->wpdb->prepare( $sql, array_merge( array( $taxonomy ), $values ) ) ?? '';

		$ids = array();

		foreach ( $this->wpdb->get_col( $sql ) as $row ) {
			$id = (int) $row;

			if ( $id < 1 ) {
				continue;
			}

			$ids[] = $id;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * 为一条 JOIN 分配别名；首条直接用表名，后续用 tt1 / tt2 避免冲突。
	 *
	 * @return string term_relationships 的表名或别名
	 */
	private function nextAlias(): string {
		$index = $this->aliasIndex++;
		$alias = $this->wpdb->term_relationships;

		if ( $index > 0 ) {
			$alias = 'tt' . $index;
		}

		return $alias;
	}
}
