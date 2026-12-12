<?php
declare( strict_types=1 );

namespace App\DB;

/**
 * 行读的请求内缓存（对齐 wnd WPDB_Row_Cache 的职责，但仅限请求内，不持久化）。
 *
 * 缓存按「表 => 缓存键 => 条目」组织，条目记录结果与行级身份：
 * - ids：缓存结果涉及的主键（主键等值读，或身份字段读命中行时）；
 * - uniq：身份字段等值读的字段与值（空结果时用于被同值的 insert 失效）；
 * - 两者均为 null 的条目全表敏感，任何写库都清。
 *
 * 静态属性跨请求残留由 Application::handle() 每请求调用 reset()
 * 释放，worker 模式同样安全。
 */
final class RequestRowCache {

	/** @var array<string, array<string, array{result: mixed, ids: ?array<int, int>, uniq: ?array<string, string>}>> */
	private static array $entries = array();

	/**
	 * 每请求开头清空；由 Application::handle() 调用。
	 * @return void 无返回值
	 */
	public static function reset(): void {
		static::$entries = array();
	}

	/**
	 * 生成缓存键：先按顶层字段名排序条件，再 md5(条件) + md5(列)。
	 * serialize 保证条件结构完全一致才命中；字段排列顺序不影响缓存键。
	 * kind 区分单行（row）与多行（list）读，避免两种结果形状共用一键。
	 * @param string $kind    row 或 list
	 * @param array<string, mixed> $where   查询条件
	 * @param ?array<int, string>  $columns 列白名单，null 表示全部列
	 * @return string 缓存键
	 */
	public static function key( string $kind, array $where, ?array $columns ): string {
		ksort( $where );

		return $kind . '|' . md5( serialize( $where ) ) . '|' . ( $columns === null ? '*' : md5( serialize( $columns ) ) );
	}

	/**
	 * 读缓存条目。
	 * @param string $table 表名
	 * @param string $key   缓存键
	 * @return ?array{result: mixed, ids: ?array<int, int>, uniq: ?array<string, string>} 无条目返回 null
	 */
	public static function get( string $table, string $key ): ?array {
		return static::$entries[ $table ][ $key ] ?? null;
	}

	/**
	 * 写入缓存条目。
	 * @param string $table 表名
	 * @param string $key   缓存键
	 * @param mixed  $result 行或行数组
	 * @param ?array<int, int> $ids  条目涉及的主键；null 表示不可行级定位
	 * @param ?array<string, string> $uniq 身份字段等值（字段 => 值）；null 表示无
	 * @return void 无返回值
	 */
	public static function set( string $table, string $key, mixed $result, ?array $ids, ?array $uniq ): void {
		static::$entries[ $table ][ $key ] = array(
			'result' => $result,
			'ids'    => $ids,
			'uniq'   => $uniq,
		);
	}

	/**
	 * 写库成功后的失效（借鉴 wnd WPDB_Row_Cache::clean_row_cache）：
	 * - 全表敏感条目（ids 与 uniq 均为 null）任何写都清；
	 * - 主键写按 ids 清掉涉及该行的条目（含「主键不存在」的空读条目，同主键的
	 *   后续 insert 也清它）；
	 * - 插入/更新按写入值清 uniq 声明字段的条目（空读条目因新行出现而过期，或
	 *   唯一值被改写）。
	 * @param string $table 表名
	 * @param ?int $pk 受影响行主键；null 表示无法定位（此时整表条目全部清空）
	 * @param array<string, string|int|null> $written 写入的列值，用于反查身份字段条目
	 * @return void 无返回值
	 */
	public static function flush( string $table, ?int $pk, array $written ): void {
		if ( ! isset( static::$entries[ $table ] ) ) {
			return;
		}

		if ( $pk === null ) {
			unset( static::$entries[ $table ] );
			return;
		}

		// 反查只关心标量列值：Medoo raw 对象、数组等无法与字符串化的 uniq 值比较。
		$writtenScalars = array();
		foreach ( $written as $column => $value ) {
			if ( is_scalar( $value ) ) {
				$writtenScalars[ $column ] = (string) $value;
			}
		}

		foreach ( static::$entries[ $table ] as $key => $entry ) {
			$hitIds  = $entry['ids'] !== null && in_array( $pk, $entry['ids'], true );
			$hitUniq = $entry['uniq'] !== null && array_intersect_uassoc( $entry['uniq'], $writtenScalars, 'strcasecmp' ) !== array();
			if ( ( $entry['ids'] === null && $entry['uniq'] === null ) || $hitIds || $hitUniq ) {
				unset( static::$entries[ $table ][ $key ] );
			}
		}

		if ( static::$entries[ $table ] === array() ) {
			unset( static::$entries[ $table ] );
		}
	}

	/**
	 * 从读条件与结果推导条目的行级身份：主键等值记 ids；表声明的缓存身份等值记 uniq
	 * （命中行时同时记 ids）；其余返回全 null（全表敏感）。
	 *
	 * 声明支持单字段与复合元组（对齐 wnd object_cache_fields）：字符串为单字段身份，
	 * 字符串数组为联合身份——元组内全部字段等值才构成缓存身份。
	 *
	 * @param array<string, mixed> $where      读条件
	 * @param ?array<string, mixed> $row      命中的行；未命中为 null
	 * @param string $primaryKey 表主键列名
	 * @param array<int, string|array<int, string>> $uniqueKeys 表声明的缓存身份字段
	 * @return array{ids: ?array<int, int>, uniq: ?array<string, string>}
	 */
	public static function readIdentity( array $where, ?array $row, string $primaryKey, array $uniqueKeys ): array {
		$identity = array( 'ids' => null, 'uniq' => null );

		$pkId = static::affectedRowId( $where, $primaryKey );
		if ( $pkId !== null ) {
			$identity['ids'] = array( $pkId );
			return $identity;
		}

		// 缓存身份匹配：条件全部为标量等值，且字段集合与某个声明完全一致（单字段或元组）。
		foreach ( $where as $value ) {
			if ( ! is_scalar( $value ) ) {
				return $identity;
			}
		}

		$fields = array_keys( $where );
		foreach ( $uniqueKeys as $spec ) {
			$specFields = is_array( $spec ) ? $spec : array( $spec );
			sort( $specFields );
			$whereFields = $fields;
			sort( $whereFields );
			if ( $specFields !== $whereFields ) {
				continue;
			}

			$uniq = array();
			foreach ( $specFields as $field ) {
				$uniq[ $field ] = (string) $where[ $field ];
			}

			$identity['uniq'] = $uniq;
			if ( $row !== null && isset( $row[ $primaryKey ] ) ) {
				$identity['ids'] = array( (int) $row[ $primaryKey ] );
			}
			return $identity;
		}

		return $identity;
	}

	/**
	 * 从条件推断受影响行主键：仅当 where 的有效条件只有一个主键等值时返回该值，
	 * 其余情况（多条件、IN、无主键）返回 null，失效退回整表清空，宁可多清不可漏清。
	 * @param array<string, mixed> $where 条件（读侧用于判定可精确缓存的读，写侧用于定位受影响行）
	 * @param string $primaryKey 表主键列名
	 * @return ?int 主键值；null 表示无法定位
	 */
	public static function affectedRowId( array $where, string $primaryKey ): ?int {
		$controls   = array( 'ORDER', 'LIMIT', 'GROUP', 'HAVING' );
		$conditions = 0;
		$id         = null;

		foreach ( $where as $key => $value ) {
			if ( in_array( $key, $controls, true ) ) {
				continue;
			}
			$conditions++;
			$isScalarId = is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) );
			if ( $key === $primaryKey && $isScalarId ) {
				$id = (int) $value;
			}
		}

		return ( $conditions === 1 && $id !== null ) ? $id : null;
	}
}
