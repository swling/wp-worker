<?php
declare( strict_types=1 );

namespace App\DB\Query;

use InvalidArgumentException;

/**
 * orderby / order 参数：只校验排序方向与参数形态，字段合法性由调用方负责。
 *
 * 客户端输入的 orderby 在请求参数解析器里做枚举校验；底层信任内部调用方，
 * 允许传带表名或别名限定的完整表达式（如 pa.total_views）。
 */
final class OrderQuery {
	/** @var array<int, string> */
	private const ORDERS = array( 'ASC', 'DESC' );

	private readonly QueryBindings $bindings;

	/**
	 * @param QueryBindings $bindings 表名与默认排序字段绑定
	 */
	public function __construct( QueryBindings $bindings ) {
		$this->bindings = $bindings;
	}

	/**
	 * 生成 ORDER BY 片段。
	 *
	 * @param array<string, mixed> $args 已合并默认值的查询参数
	 * @return string 排序片段，如 `wp_posts.post_date DESC` 或 `pa.total_views DESC`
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

		if ( ! is_string( $orderby ) || $orderby === '' ) {
			throw new InvalidArgumentException( 'orderby must be a non-empty string' );
		}

		// 带表名或别名限定的表达式原样使用；裸字段名补本表前缀。
		$column = str_contains( $orderby, '.' ) ? $orderby : $this->bindings->table . '.' . $orderby;

		return $column . ' ' . $order;
	}
}
