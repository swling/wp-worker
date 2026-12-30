<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Cache\CacheBackendFactory;
use App\Cache\Invalidator;
use App\Cache\ObjectCache;

/**
 * 行级精确缓存门面：按表声明的唯一身份等值读缓存整行，写时按旧行反推键逐键删除。
 *
 * 对齐插件 wnd WPDB_Row_Cache 的单行精确缓存口径：
 * - 只有查询条件字段集合与声明的身份字段完全一致且全为标量等值时才缓存整行，其余读不进本层；
 * - 行级键为 md5( json_encode( 字段排序且标量带类型标记的 where ) )，组为 row:表名；
 * - 不缓存空结果，新行插入不会让已有缓存变旧；
 * - 写前由本类读旧行（优先复用行级缓存），写后按旧行与新行反推两行对应的全部缓存键并逐条删除；
 *   无法定位旧行的批量写由本类整组清空兜底。
 *
 * 底层复用 ObjectCache（请求内 runtime + 可替换的持久化后端），后端不可用时自动退化为
 * 仅请求内缓存；按对象 ID 聚合的组缓存由 Rows 负责。多行结果缓存按表代际整体失效，
 * 与单行精确缓存分组存放，由 Row 按表声明是否开启。
 */
final class RowObjectCache {

	/** @var string 表名，不带 wp_ 前缀，用于读取表代际 */
	private string $table;

	/** @var array<int, array<int, string>> 归一后的身份字段组合，每项为字段名数组 */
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
	 * @param array<string, mixed> $options row_cache 是否启用行级缓存、select_cache 是否启用多行结果缓存、
	 *                                      primary_key 主键列、unique_keys 身份字段声明。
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
	 * 读整行缓存；未启用行级缓存、条件不匹配身份或未命中均返回 null（本层不缓存空结果）。
	 *
	 * @param array<string, mixed> $where 身份等值条件。
	 * @return ?array<string, mixed> 命中的行；未命中或条件不匹配返回 null。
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
	 * 写入整行缓存；仅身份等值读入缓存，过期时间取当前缓存配置。
	 * 持久化未启用时由 ObjectCache 用请求内缓存兜底。
	 *
	 * @param array<string, mixed> $where 身份等值条件。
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
	 * 写前读取旧行，供行级精确缓存反推身份键；条件不构成身份时不读，交由写后整组清空兜底。
	 *
	 * @param array<string, mixed> $where 写条件。
	 * @param callable $queryOldRow 未命中缓存时查库取旧行的回调。
	 * @return ?array<string, mixed> 旧行；未启用行级缓存、无法定位单行或未命中返回 null。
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
	 * 更新或删除后失效行级缓存：能定位旧行时按身份逐键删除，否则整组清空兜底。
	 *
	 * @param ?array<string, mixed> $oldRow 写前读到的旧行。
	 * @param array<string, mixed> $writeData 合并写入的新值；原子加减与删除传空数组。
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
	 * 读多行结果缓存；未启用表开关、条件含不可序列化值或未命中时 $found 为 false。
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
	 * 按已声明的身份字段批量写入行级缓存；供批量预取填充分离的行级键。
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
	 * 按批量身份字段读取已缓存的行，只处理该字段单独构成身份的 ID。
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
	 * 写多行结果缓存；空结果不缓存，避免缓存写入开销。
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
	 * 判断条件是否构成声明的身份等值读；身份值须为合法 UTF-8，避免键编码失败。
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
	 * 按旧行与新行的身份字段反推所有缓存键并逐条删除。
	 * 身份列被改写时，旧行清旧键、新行清新键，避免唯一值转移后留下脏缓存。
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
	 * 生成身份条件对应的缓存键：字段排序、值转字符串后 json 编码再 md5；编码失败返回 null。
	 *
	 * @param array<string, mixed> $where 身份等值条件。
	 * @return ?string 缓存键；编码失败为 null。
	 */
	private function getRowCacheKey( array $where ): ?string {
		$payload = $this->encodeKey( $where );

		return $payload === null ? null : md5( $payload );
	}

	/**
	 * 根据一行数据生成该行在每个身份字段组合下对应的缓存键。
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
	 * 身份条件归一化后做 JSON 编码；非法 UTF-8 等编码失败返回 null。
	 * 标量带类型标记，与多行结果缓存键口径一致，避免 false / '' 与 true / 1 碰撞。
	 *
	 * @param array<string, mixed> $where 身份等值条件。
	 * @return ?string JSON 串；编码失败为 null。
	 */
	private function encodeKey( array $where ): ?string {
		$payload = json_encode( static::normalizeForCache( $where ) );

		return $payload === false ? null : $payload;
	}

	/**
	 * 多行结果缓存键：表代际 + 归一化查询条件一起哈希；输出列白名单不参与。
	 * 条件含 Medoo::raw 等对象或代际读取失败时返回 null 跳过缓存。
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
	 * 递归归一化缓存键内容：字段排序、标量值带类型标记，避免类型碰撞与顺序造成同义键分裂。
	 *
	 * @param mixed $value 待归一的条件或列声明。
	 * @return mixed 归一后的标量或数组。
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
