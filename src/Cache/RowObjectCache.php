<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Cache\Backend\CacheBackendFactory;
use App\Cache\Invalidator;
use App\Cache\ObjectCache;

/**
 * 行级精确缓存与多行结果缓存的统一入口：按主键或唯一键缓存整行，写库后按对应的缓存键逐条失效。
 *
 * 口径对齐插件 wnd WPDB_Row_Cache：
 * - 查询条件恰好覆盖某个声明的身份字段组合、且全为标量等值时才缓存整行，其余查询不进这一层；
 * - 行级键由排序后的条件生成 md5，缓存组为 row:表名；
 * - 不缓存查不到行的空结果，因此插入新行不会让已有缓存失效；
 * - 写前先取旧行（优先复用行级缓存），写后根据旧行和新行算出全部身份键并逐条删除；
 *   无法定位旧行的批量写，退化为清空整个行级缓存组。
 *
 * 底层复用 ObjectCache（请求内 L1 + 可替换的持久化后端），后端不可用时自动退化为只走请求内缓存。
 * 按对象 ID 聚合的组缓存由 Rows 负责。多行结果缓存按表代际整体失效，与单行精确缓存分开放置，
 * 由 Row 按各表的声明决定是否开启。
 */
final class RowObjectCache {

	/** @var string 表名，不带 wp_ 前缀，用于读取表代际键 */
	private string $table;

	/** @var array<int, array<int, string>> 规范化后的身份字段组合，每项是一组字段名 */
	private array $identityFields;

	/** @var string 行级缓存组名 */
	private string $group;

	/** @var string 多行结果缓存组名 */
	private string $selectGroup;

	/** @var bool 是否启用行级精确缓存 */
	private bool $rowCacheEnabled;

	/** @var bool 是否启用多行结果缓存 */
	private bool $selectCacheEnabled;

	/**
	 * @param string $table 表名，不带 wp_ 前缀。
	 * @param array<string, mixed> $options row_cache 是否开启行级缓存，select_cache 是否开启多行结果缓存，
	 *                                      primary_key 主键列，unique_keys 主键之外的身份字段声明。
	 */
	public function __construct( string $table, array $options = array() ) {
		$this->table              = $table;
		$this->group              = 'row:' . $table;
		$this->selectGroup        = 'select:' . $table;
		$this->rowCacheEnabled    = (bool) ( $options['row_cache'] ?? true );
		$this->selectCacheEnabled = (bool) ( $options['select_cache'] ?? true );
		$this->identityFields     = array();

		$identityFields = is_array( $options['unique_keys'] ?? null ) ? $options['unique_keys'] : array();
		$primaryKey     = (string) ( $options['primary_key'] ?? '' );
		if ( $primaryKey !== '' ) {
			array_unshift( $identityFields, $primaryKey );
		}

		foreach ( $identityFields as $spec ) {
			$fields = is_array( $spec ) ? array_values( $spec ) : array( $spec );
			if ( $fields !== array() ) {
				sort( $fields );
				$this->identityFields[] = $fields;
			}
		}
	}

	/**
	 * 读取整行缓存。未开启行级缓存、查询条件不能按身份字段唯一定位一行、或缓存未命中时都返回 null；
	 * 本层不缓存空结果。
	 *
	 * @param array<string, mixed> $where 按身份字段精确匹配的条件。
	 * @return ?array<string, mixed> 命中的整行数据；未命中或条件无法唯一定位一行时返回 null。
	 */
	public function getRow( array $where ): ?array {
		if ( ! $this->rowCacheEnabled || ! $this->matchesIdentity( $where ) ) {
			return null;
		}

		$key = $this->getRowCacheKey( $where );
		if ( $key === null ) {
			return null;
		}

		$found = false;
		$value = ObjectCache::get( $key, $this->group, $found );
		return $found && is_array( $value ) ? $value : null;
	}

	/**
	 * 缓存整行数据。只为能按身份字段唯一定位一行的查询建缓存，过期时间取当前缓存配置；
	 * 未启用持久化后端时，ObjectCache 会自动退化为请求内缓存。
	 *
	 * @param array<string, mixed> $where 按身份字段精确匹配的条件。
	 * @param array<string, mixed> $row 命中的整行数据。
	 * @return void 无返回值。
	 */
	public function setRow( array $where, array $row ): void {
		if ( ! $this->rowCacheEnabled || ! $this->matchesIdentity( $where ) || $row === array() ) {
			return;
		}

		$ttl = CacheBackendFactory::defaultTtl();
		$key = $this->getRowCacheKey( $where );
		if ( $key === null ) {
			return;
		}

		ObjectCache::set( $key, $row, $this->group, $ttl );
	}

	/**
	 * 写库前先取旧行，用来算出需要失效的行级缓存键。条件不能按身份字段唯一定位一行时不去查，
	 * 写库后直接清空整个行级缓存组兜底。
	 *
	 * @param array<string, mixed> $where 写条件。
	 * @param callable $queryOldRow 缓存未命中时查库取旧行的回调。
	 * @return ?array<string, mixed> 旧行；未开启行级缓存、无法定位单行或未查到时返回 null。
	 */
	public function loadOldRow( array $where, callable $queryOldRow ): ?array {
		if ( ! $this->rowCacheEnabled || ! $this->matchesIdentity( $where ) ) {
			return null;
		}

		$cached = $this->getRow( $where );
		if ( $cached !== null ) {
			return $cached;
		}

		$oldRow = $queryOldRow();
		return is_array( $oldRow ) && $oldRow !== array() ? $oldRow : null;
	}

	/**
	 * 更新或删除后失效行级缓存：能定位旧行就按身份键逐条删除，否则清空整个行级缓存组。
	 *
	 * @param ?array<string, mixed> $oldRow 写前读到的旧行。
	 * @param array<string, mixed> $writeData 本次写入的字段值；原子加减与删除传空数组。
	 * @param int $affected 受影响行数。
	 * @return void 无返回值。
	 */
	public function cleanAfterWrite( ?array $oldRow, array $writeData, int $affected ): void {
		if ( ! $this->rowCacheEnabled || $affected <= 0 ) {
			return;
		}

		if ( $oldRow === null ) {
			ObjectCache::flushGroup( $this->group );
			return;
		}

		$newRow = $writeData === array() ? array() : array_merge( $oldRow, $writeData );
		$this->deleteIdentityKeys( $oldRow, $newRow );
	}

	/**
	 * 读取多行结果缓存。表未开启多行结果缓存、查询条件含无法序列化的值、或缓存未命中时，
	 * $found 均为 false。
	 *
	 * @param array<string, mixed> $where Medoo 查询条件。
	 * @param ?bool $found 是否命中，由调用方按引用传入。
	 * @return array<int, array<string, mixed>> 命中的全列行数组；未命中为空数组。
	 */
	public function getSelectRows( array $where, ?bool &$found ): array {
		$found = false;
		if ( ! $this->selectCacheEnabled ) {
			return array();
		}

		$key = $this->getSelectCacheKey( $where );
		if ( $key === null ) {
			return array();
		}

		$value = ObjectCache::get( $key, $this->selectGroup, $found );

		return $found && is_array( $value ) ? $value : array();
	}

	/**
	 * 按各行声明的身份字段批量写入行级缓存，供批量预取使用；与多行结果缓存分开存放。
	 *
	 * @param array<int, array<string, mixed>> $rows 全列行数组。
	 * @return void 无返回值。
	 */
	public function setRowsByIdentity( array $rows ): void {
		if ( ! $this->rowCacheEnabled || $rows === array() ) {
			return;
		}

		$items = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || $row === array() ) {
				continue;
			}

			foreach ( $this->identityKeys( $row ) as $key ) {
				$items[ $key ] = $row;
			}
		}

		if ( $items === array() ) {
			return;
		}

		ObjectCache::setMultiple( $items, $this->group, CacheBackendFactory::defaultTtl() );
	}

	/**
	 * 按给定的身份字段批量读取已缓存的行。只有该字段单独就能构成身份时才参与读取。
	 *
	 * @param string $field 身份字段名。
	 * @param array<int, mixed> $ids 身份值列表。
	 * @return array<int, array<string, mixed>> 命中的全列行数组。
	 */
	public function getRowsByIdentity( string $field, array $ids ): array {
		if ( ! $this->rowCacheEnabled || $ids === array() ) {
			return array();
		}

		$keys = array();
		foreach ( $ids as $id ) {
			$where = array( $field => $id );
			if ( ! $this->matchesIdentity( $where ) ) {
				continue;
			}
			$key = $this->getRowCacheKey( $where );
			if ( $key !== null ) {
				$keys[ $key ] = true;
			}
		}

		if ( $keys === array() ) {
			return array();
		}

		$values = ObjectCache::getMultiple( array_keys( $keys ), $this->group );
		$rows   = array();
		foreach ( $values as $value ) {
			if ( is_array( $value ) && $value !== array() ) {
				$rows[] = $value;
			}
		}

		return $rows;
	}

	/**
	 * 写入多行结果缓存。空结果不写缓存，省去无意义的写入。
	 *
	 * @param array<string, mixed> $where Medoo 查询条件。
	 * @param array<int, array<string, mixed>> $rows 命中的全列行数组。
	 * @return void 无返回值。
	 */
	public function setSelectRows( array $where, array $rows ): void {
		if ( ! $this->selectCacheEnabled || $rows === array() ) {
			return;
		}

		$key = $this->getSelectCacheKey( $where );
		if ( $key === null ) {
			return;
		}

		ObjectCache::set( $key, $rows, $this->selectGroup, CacheBackendFactory::defaultTtl() );
	}

	/**
	 * 判断查询条件是否恰好覆盖某个声明的身份字段组合，且全为标量等值比较。
	 * 条件值须为合法 UTF-8，否则 JSON 编码会失败。
	 *
	 * @param array<string, mixed> $where 查询或写条件。
	 * @return bool 匹配任一身份字段组合返回 true。
	 */
	private function matchesIdentity( array $where ): bool {
		if ( $where === array() ) {
			return false;
		}

		$fields = array();
		foreach ( $where as $field => $value ) {
			if ( ! is_scalar( $value ) || preg_match( '//u', (string) $value ) !== 1 ) {
				return false;
			}
			$fields[] = (string) $field;
		}

		sort( $fields );
		foreach ( $this->identityFields as $spec ) {
			if ( $spec === $fields ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 用旧行和新行的身份字段算出各自对应的缓存键，再逐条删除。
	 * 身份列的值被改写时，旧键和新键都要清掉，避免留下指向旧值的脏缓存。
	 *
	 * @param array<string, mixed> $oldRow 写前读到的旧行。
	 * @param array<string, mixed> $newRow 合并写入值后的新行。
	 * @return void 无返回值。
	 */
	private function deleteIdentityKeys( array $oldRow, array $newRow ): void {
		$keys = array_unique( array_merge( $this->identityKeys( $oldRow ), $this->identityKeys( $newRow ) ) );
		if ( $keys === array() ) {
			return;
		}

		ObjectCache::deleteMultiple( array_values( $keys ), $this->group );
	}

	/**
	 * 生成身份条件对应的缓存键：按键排序并给标量加类型标记后做 JSON 编码，再取 md5；
	 * 编码失败返回 null。
	 *
	 * @param array<string, mixed> $where 按身份字段精确匹配的条件。
	 * @return ?string 缓存键；编码失败为 null。
	 */
	private function getRowCacheKey( array $where ): ?string {
		$payload = $this->encodeKey( $where );

		return $payload === null ? null : md5( $payload );
	}

	/**
	 * 一行数据在每组身份字段下各对应一个缓存键，这里把这些键全部算出来。
	 *
	 * @param array<string, mixed> $row 行数据。
	 * @return array<int, string> 缓存键列表。
	 */
	private function identityKeys( array $row ): array {
		$keys = array();
		foreach ( $this->identityFields as $spec ) {
			$where = array();
			foreach ( $spec as $field ) {
				if ( ! isset( $row[ $field ] ) || ! is_scalar( $row[ $field ] ) ) {
					continue 2;
				}
				$where[ $field ] = $row[ $field ];
			}
			$payload = $this->encodeKey( $where );
			if ( $payload === null ) {
				continue;
			}
			$keys[] = md5( $payload );
		}

		return $keys;
	}

	/**
	 * 把条件规范化后做 JSON 编码，非法 UTF-8 等导致编码失败时返回 null。
	 * 标量附带类型标记，与多行结果缓存键保持一致，避免 false 与 ''、true 与 1 转成字符串后撞键。
	 *
	 * @param array<string, mixed> $where 按身份字段精确匹配的条件。
	 * @return ?string JSON 串；编码失败为 null。
	 */
	private function encodeKey( array $where ): ?string {
		$payload = json_encode( static::normalizeForCache( $where ) );

		return $payload === false ? null : $payload;
	}

	/**
	 * 多行结果缓存键由表代际与规范化后的查询条件一起哈希得到，输出列白名单不参与。
	 * 条件里含 Medoo::raw 等对象、或读不到表代际时返回 null，跳过缓存。
	 *
	 * @param array<string, mixed> $where Medoo 查询条件。
	 * @return ?string 缓存键；跳过缓存时为 null。
	 */
	private function getSelectCacheKey( array $where ): ?string {
		if ( static::hasUnsupportedValue( $where ) ) {
			return null;
		}

		$generation = Invalidator::getTableGeneration( $this->table );
		if ( $generation === null ) {
			return null;
		}

		$payload = json_encode(
			array(
				'gen'   => $generation,
				'where' => static::normalizeForCache( $where ),
			),
			JSON_UNESCAPED_UNICODE
		);

		return $payload === false ? null : md5( $payload );
	}

	/**
	 * 递归规范化缓存键内容：数组按键排序，标量附加类型标记，
	 * 既避免不同类型撞键，也避免相同条件因书写顺序不同生成不同缓存键。
	 *
	 * @param mixed $value 待规范化的条件或列声明。
	 * @return mixed 规范化后的标量或数组。
	 */
	private static function normalizeForCache( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			if ( $value === null ) {
				return null;
			}
			return gettype( $value ) . ':' . (string) $value;
		}

		$normalized = array();
		foreach ( $value as $key => $item ) {
			$normalized[ $key ] = static::normalizeForCache( $item );
		}
		ksort( $normalized );

		return $normalized;
	}

	/**
	 * 检查条件中是否含对象或资源等无法稳定序列化的值。
	 *
	 * @param mixed $value 待检查的条件或列声明。
	 * @return bool 含不可序列化值返回 true。
	 */
	private static function hasUnsupportedValue( mixed $value ): bool {
		if ( is_object( $value ) || is_resource( $value ) ) {
			return true;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( static::hasUnsupportedValue( $item ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
