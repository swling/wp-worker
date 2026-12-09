<?php
declare( strict_types=1 );

namespace App\DB\Query;

use InvalidArgumentException;

/**
 * orderby / order 参数：排序字段走绑定提供的白名单，不接受任意表达式。
 */
final class OrderQuery {
	/** @var array<int, string> */
	private const ORDERS = array( 'ASC', 'DESC' );

	private readonly QueryBindings $bindings;

	/**
	 * @param QueryBindings $bindings 表名与排序字段白名单绑定
	 */
	public function __construct( QueryBindings $bindings ) {
		$this->bindings = $bindings;
	}

	/**
	 * 生成 ORDER BY 片段。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return string 排序片段，如 `wp_posts.post_date DESC`
	 */
	public function build( array $args ): string {
		$orderby = $args['orderby'] ?? $this->bindings->orderColumns[0];
		$order   = strtoupper( (string) ( $args['order'] ?? 'DESC' ) );

		if ( ! in_array( $order, static::ORDERS, true ) ) {
			throw new InvalidArgumentException( 'order 只能是 ASC 或 DESC' );
		}

		if ( $orderby === 'rand' ) {
			return 'RAND()';
		}

		if ( ! is_string( $orderby ) ) {
			throw new InvalidArgumentException( 'orderby 必须是字符串' );
		}

		if ( ! in_array( $orderby, $this->bindings->orderColumns, true ) ) {
			throw new InvalidArgumentException( 'orderby 字段不在允许范围内' );
		}

		return $this->bindings->table . '.' . $orderby . ' ' . $order;
	}
}
