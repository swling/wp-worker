<?php
declare( strict_types=1 );

namespace App\DB\Query;

use App\DB\Table\Wpdb;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * date_query 参数：独立生成日期相关的 WHERE 条件。
 *
 * 参数格式：
 *   array(
 *     'relation' => 'AND',
 *     array( 'column' => 'post_date', 'year' => 2026, 'month' => 12 ),
 *     array( 'after' => '2026-12-01 00:00:00', 'inclusive' => false ),
 *   )
 * relation 取 AND（默认）/ OR，连接多个条款；column 取 QueryBindings 的 dateColumns
 * 之一（默认第一项）；year / month / day / hour / minute / second 为整数，使用部件
 * 必须给 year，未给的更小单位从最小值起算；after / before 为完整
 * 'YYYY-MM-DD HH:MM:SS' 字符串；inclusive 默认 true，决定是否包含边界。
 * 条款不嵌套，不支持周与星期、相对日期。
 *
 * 日期列与白名单由 QueryBindings 传入，posts / users / comments 共用本类。
 * 日期部件统一转成半开区间 [start, end)，对日期列索引友好。
 */
final class DateQuery {
	/** @var array<int, string> */
	private const UNITS = array( 'year', 'month', 'day', 'hour', 'minute', 'second' );

	/** @var array<int, string> */
	private const RELATIONS = array( 'AND', 'OR' );

	private readonly Wpdb $wpdb;

	private readonly QueryBindings $bindings;

	/**
	 * @param Wpdb          $wpdb     当前域名的 $wpdb 兼容实例，用于转义值
	 * @param QueryBindings $bindings 表名与日期字段白名单绑定
	 */
	public function __construct( Wpdb $wpdb, QueryBindings $bindings ) {
		$this->wpdb     = $wpdb;
		$this->bindings = $bindings;
	}

	/**
	 * 把 date_query 参数变成一个 WHERE 条件；参数为空时返回 null。
	 *
	 * @param array<string, mixed> $dateQuery WP_Query 风格的 date_query
	 * @return ?string 已转义的条件片段，无有效条款时为 null
	 */
	public function build( array $dateQuery ): ?string {
		if ( $dateQuery === array() ) {
			return null;
		}

		$relation = strtoupper( (string) ( $dateQuery['relation'] ?? 'AND' ) );

		if ( ! in_array( $relation, static::RELATIONS, true ) ) {
			throw new InvalidArgumentException( 'date_query 的 relation 只能是 AND 或 OR' );
		}

		$conditions = array();

		foreach ( $dateQuery as $key => $clause ) {
			if ( $key === 'relation' ) {
				continue;
			}

			if ( ! is_array( $clause ) ) {
				throw new InvalidArgumentException( 'date_query 的条款必须是数组' );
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
	 * @param array<string, mixed> $clause 单个 date_query 条款
	 * @return string 已转义的条件片段
	 */
	private function buildClause( array $clause ): string {
		$column = $clause['column'] ?? $this->bindings->dateColumns[0];

		if ( ! is_string( $column ) ) {
			throw new InvalidArgumentException( 'date_query 的 column 必须是字符串' );
		}

		if ( ! in_array( $column, $this->bindings->dateColumns, true ) ) {
			throw new InvalidArgumentException( 'date_query 的 column 不在允许范围内' );
		}

		$column = $this->bindings->table . '.' . $column;

		$inclusive   = (bool) ( $clause['inclusive'] ?? true );
		$conditions  = array();
		$parts       = $this->partsCondition( $clause, $column );
		$after       = $clause['after'] ?? null;
		$before      = $clause['before'] ?? null;

		if ( $parts !== null ) {
			$conditions[] = $parts;
		}

		if ( $after !== null ) {
			$conditions[] = $this->boundaryCondition( $column, $after, $inclusive, true );
		}

		if ( $before !== null ) {
			$conditions[] = $this->boundaryCondition( $column, $before, $inclusive, false );
		}

		if ( $conditions === array() ) {
			throw new InvalidArgumentException( 'date_query 的条款没有有效条件' );
		}

		return '( ' . implode( ' AND ', $conditions ) . ' )';
	}

	/**
	 * 日期部件转半开区间；未给的月日时分秒从最小值起算，上界按最细部件进一。
	 *
	 * @param array<string, mixed> $clause 单个 date_query 条款
	 * @param string               $column 带表前缀的日期列名
	 * @return ?string 已转义的条件片段，没有日期部件时为 null
	 */
	private function partsCondition( array $clause, string $column ): ?string {
		$parts = array();

		foreach ( static::UNITS as $unit ) {
			if ( isset( $clause[ $unit ] ) ) {
				if ( ! is_numeric( $clause[ $unit ] ) ) {
					throw new InvalidArgumentException( 'date_query 的日期部件必须是整数' );
				}

				$parts[ $unit ] = (int) $clause[ $unit ];
			}
		}

		if ( $parts === array() ) {
			return null;
		}

		if ( ! isset( $parts['year'] ) ) {
			throw new InvalidArgumentException( 'date_query 使用日期部件时必须提供 year' );
		}

		$month = $parts['month'] ?? 1;
		$day   = $parts['day'] ?? 1;

		if ( ! checkdate( $month, $day, $parts['year'] ) ) {
			throw new InvalidArgumentException( 'date_query 的日期部件非法' );
		}

		$start = sprintf(
			'%04d-%02d-%02d %02d:%02d:%02d',
			$parts['year'],
			$month,
			$day,
			$parts['hour'] ?? 0,
			$parts['minute'] ?? 0,
			$parts['second'] ?? 0
		);
		$finest = $this->finestUnit( $parts );
		$end    = ( new DateTimeImmutable( $start ) )->modify( '+1 ' . $finest )->format( 'Y-m-d H:i:s' );

		return '( ' . $column . ' >= ' . ( $this->wpdb->prepare( '%s', $start ) ?? '' )
			. ' AND ' . $column . ' < ' . ( $this->wpdb->prepare( '%s', $end ) ?? '' ) . ' )';
	}

	/**
	 * 找出已给部件中最细的粒度，用于计算区间上界。
	 *
	 * @param array<string, int> $parts 已给出的日期部件
	 * @return string 粒度单位
	 */
	private function finestUnit( array $parts ): string {
		$units = array_reverse( static::UNITS );

		foreach ( $units as $unit ) {
			if ( isset( $parts[ $unit ] ) ) {
				return $unit;
			}
		}

		return 'year';
	}

	/**
	 * after / before 边界条件；日期字符串按 ISO 格式直接比较。
	 *
	 * @param string $column     带表前缀的日期列名
	 * @param mixed  $boundary   边界日期字符串
	 * @param bool   $inclusive  是否包含边界
	 * @param bool   $isAfter    true 为 after，false 为 before
	 * @return string 已转义的条件片段
	 */
	private function boundaryCondition( string $column, mixed $boundary, bool $inclusive, bool $isAfter ): string {
		if ( ! is_string( $boundary ) ) {
			throw new InvalidArgumentException( 'date_query 的 after / before 必须是日期字符串' );
		}

		if ( $isAfter ) {
			$operator = $inclusive ? '>=' : '>';
		} else {
			$operator = $inclusive ? '<=' : '<';
		}

		return $column . ' ' . $operator . ' ' . ( $this->wpdb->prepare( '%s', $boundary ) ?? '' );
	}
}
