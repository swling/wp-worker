<?php
declare( strict_types=1 );

namespace App\WP\Query;

use InvalidArgumentException;

/**
 * 查询对象绑定：表、主键、外键与字段白名单由调用方传入。
 *
 * posts / users / comments 共用同一套条件类，差异只在这份绑定。
 */
final class QueryBindings {
	public readonly string $table;

	public readonly string $primaryKey;

	public readonly string $metaTable;

	public readonly string $foreignKey;

	/** @var array<int, string> */
	public readonly array $orderColumns;

	/** @var array<int, string> */
	public readonly array $dateColumns;

	/**
	 * @param array<string, mixed> $bindings table / primaryKey / metaTable / foreignKey / orderColumns / dateColumns
	 */
	public function __construct( array $bindings ) {
		$this->table        = $this->stringBinding( $bindings, 'table' );
		$this->primaryKey   = $this->stringBinding( $bindings, 'primaryKey' );
		$this->metaTable    = $this->stringBinding( $bindings, 'metaTable' );
		$this->foreignKey   = $this->stringBinding( $bindings, 'foreignKey' );
		$this->orderColumns = $this->columns( $bindings, 'orderColumns' );
		$this->dateColumns  = $this->columns( $bindings, 'dateColumns' );
	}

	/**
	 * 读取并校验字符串绑定。
	 *
	 * @param array<string, mixed> $bindings 绑定参数
	 * @param string               $key      绑定键名
	 * @return string 绑定值
	 */
	private function stringBinding( array $bindings, string $key ): string {
		if ( ! array_key_exists( $key, $bindings ) ) {
			throw new InvalidArgumentException( '查询绑定缺少 ' . $key );
		}

		$value = $bindings[ $key ];

		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( '查询绑定 ' . $key . ' 必须是字符串' );
		}

		if ( $value === '' ) {
			throw new InvalidArgumentException( '查询绑定 ' . $key . ' 不能为空' );
		}

		return $value;
	}

	/**
	 * 读取并校验字段名白名单。
	 *
	 * @param array<string, mixed> $bindings 绑定参数
	 * @param string               $key      绑定键名
	 * @return array<int, string> 字段名列表
	 */
	private function columns( array $bindings, string $key ): array {
		if ( ! array_key_exists( $key, $bindings ) ) {
			throw new InvalidArgumentException( '查询绑定缺少 ' . $key );
		}

		$columns = $bindings[ $key ];

		if ( ! is_array( $columns ) ) {
			throw new InvalidArgumentException( '查询绑定 ' . $key . ' 必须是数组' );
		}

		if ( $columns === array() ) {
			throw new InvalidArgumentException( '查询绑定 ' . $key . ' 不能为空' );
		}

		foreach ( $columns as $column ) {
			if ( ! is_string( $column ) ) {
				throw new InvalidArgumentException( '查询绑定的字段名必须是字符串' );
			}

			if ( $column === '' ) {
				throw new InvalidArgumentException( '查询绑定的字段名不能为空' );
			}
		}

		return array_values( $columns );
	}
}
