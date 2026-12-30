<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Cache\Backend\CacheBackendFactory;
use App\Cache\Invalidator;
use App\Cache\ObjectCache;

/**
 * 行级精确缓存与多行结果缓存的统一入口：按主键或唯一键缓存整行，写库后按对应的缓存键逐条失效。
 *
 * 口径对齐插件 wnd WPDB_Row_Cache，按写后失效方式分成两组：
 * - row:表名：按主键或 $uniqueKeys 缓存整行。getRow() / setRow() 用查询条件算键，
 *   写库后 getIdentityKeys() 从旧行和新行算键逐条删除，两侧共用 getRowCacheKey()；
 *   条件字段集合须恰好覆盖某个身份组合，且值为标量等值（只含一个值的 IN 数组先降为标量），
 *   其余查询不进这一层；不缓存空结果，插入新行不会让已有缓存失效。
 * - select:表名：按查询条件缓存多行结果，键含表代际；写库后递增表代际，旧条目等 TTL 回收。
 *
 * 底层复用 ObjectCache（请求内 L1 + 可替换的持久化后端），后端不可用时自动退化为只走请求内缓存。
 * 按对象 ID 聚合的组缓存由 Rows 负责；两组缓存是否开启由 Row 按各表声明决定。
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

			foreach ( $this->getIdentityKeys( $row ) as $key ) {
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
	 * 判断查询条件能否唯一定位一行，决定读写与写前取旧行是否走 row: 组。
	 *
	 * 条件字段集合须恰好等于主键或 $uniqueKeys 声明的某一组，且值都是合法 UTF-8 标量。
	 * 详情页常把 post_status 传成 array('publish')，normalizeKey() 会先把它降为标量，
	 * 这样读缓存与写后从行值算出的键一致；多元素数组降不了，直接跳过行级缓存。
	 *
	 * @param array<string, mixed> $where 查询或写条件。
	 * @return bool true 表示可按某个身份组读写整行；false 表示直接查库，写后由 cleanAfterWrite() 清空整个行级组兜底。
	 */
	private function matchesIdentity( array $where ): bool {
		if ( ! static::canBuildKey( $where ) ) {
			return false;
		}

		$where = static::normalizeKey( $where );
		if ( ! is_array( $where ) || $where === array() ) {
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
	 * 用旧行和新行的身份字段算出对应的行级缓存键，再逐条删除。
	 * 身份列被改写时旧值和新值对应的键都要清掉，避免唯一值转移后留下脏缓存。
	 *
	 * @param array<string, mixed> $oldRow 写前读到的旧行。
	 * @param array<string, mixed> $newRow 合并写入值后的新行。
	 * @return void 无返回值。
	 */
	private function deleteIdentityKeys( array $oldRow, array $newRow ): void {
		$keys = array_unique( array_merge( $this->getIdentityKeys( $oldRow ), $this->getIdentityKeys( $newRow ) ) );
		if ( $keys === array() ) {
			return;
		}

		ObjectCache::deleteMultiple( array_values( $keys ), $this->group );
	}

	/**
	 * 算出按身份条件读单行时对应的 row: 组键。
	 *
	 * 读缓存和写后失效（getIdentityKeys()）共用本方法，让查询条件算出的键与从数据库行值
	 * 算出的键对上；否则写后删不掉缓存。原始 $where 仍原样交给 Medoo 生成 SQL。
	 *
	 * @param array<string, mixed> $where 查询或写条件，读路径须已通过 matchesIdentity()。
	 * @return ?string 行级缓存键；null 表示条件无法编码，调用方跳过缓存直接查库。
	 */
	private function getRowCacheKey( array $where ): ?string {
		$payload = json_encode( static::normalizeKey( $where ) );

		return $payload === false ? null : md5( $payload );
	}

	/**
	 * 算出一行在主键与 $uniqueKeys 各组身份下对应的全部 row: 组键，供写后逐条删除。
	 *
	 * @param array<string, mixed> $row 写前旧行或合并写入后的新行。
	 * @return array<int, string> 需要删除的缓存键；某组身份字段缺失或非标量时跳过该组。
	 */
	private function getIdentityKeys( array $row ): array {
		$keys = array();
		foreach ( $this->identityFields as $spec ) {
			$where = array();
			foreach ( $spec as $field ) {
				if ( ! isset( $row[ $field ] ) || ! is_scalar( $row[ $field ] ) ) {
					continue 2;
				}
				$where[ $field ] = $row[ $field ];
			}
			$key = $this->getRowCacheKey( $where );
			if ( $key !== null ) {
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * 算出 select: 组的键，供 getSelectRows() 与 setSelectRows() 读写多行结果。
	 *
	 * 键由表代际和查询条件组成：写库后递增表代际，该键自然不再命中，
	 * 因此允许数组（IN）、null 等非标量条件，不需要按行反推失效键。
	 *
	 * @param array<string, mixed> $where Medoo 查询条件，可含数组、null 等非标量值。
	 * @return ?string 多行结果缓存键；含对象/资源或读不到表代际时返回 null，调用方跳过缓存直接查库。
	 */
	private function getSelectCacheKey( array $where ): ?string {
		if ( ! static::canBuildKey( $where ) ) {
			return null;
		}

		$generation = Invalidator::getTableGeneration( $this->table );
		if ( $generation === null ) {
			return null;
		}

		$payload = json_encode(
			array(
				'gen'   => $generation,
				'where' => static::normalizeKey( $where ),
			),
			JSON_UNESCAPED_UNICODE
		);

		return $payload === false ? null : md5( $payload );
	}

	/**
	 * 把查询条件整理成稳定的可哈希结构，供行级键与多行结果键共用。
	 *
	 * 按键排序让字段书写顺序不影响键，索引数组按值排序让 IN 列表顺序不影响命中，
	 * 只含一个值的索引数组直接降为标量，让 IN (单值) 与等值查询算出同一个键。
	 * 标量附加类型标记，避免 false 与 ''、true 与 1 转换后相同而撞键；
	 * 关联数组只排键不排值，保留字段与条件的对应关系。
	 *
	 * @param mixed $value 查询条件或其中单个值。
	 * @return mixed 排序并带类型标记后的数组或标量，供 json_encode() 序列化。
	 */
	private static function normalizeKey( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			if ( $value === null ) {
				return null;
			}
			return gettype( $value ) . ':' . (string) $value;
		}

		$normalized = array();
		foreach ( $value as $key => $item ) {
			$normalized[ $key ] = static::normalizeKey( $item );
		}
		ksort( $normalized );

		if ( array_is_list( $value ) ) {
			if ( count( $normalized ) === 1 ) {
				return reset( $normalized );
			}
			sort( $normalized, SORT_STRING );
		}

		return $normalized;
	}

	/**
	 * 检查查询条件能否稳定编成缓存键，典型不可用的是 Medoo::raw 等对象或资源。
	 *
	 * @param mixed $value 查询条件或其中单个值。
	 * @return bool false 表示跳过多行结果缓存，直接查库。
	 */
	private static function canBuildKey( mixed $value ): bool {
		if ( is_object( $value ) || is_resource( $value ) ) {
			return false;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( ! static::canBuildKey( $item ) ) {
					return false;
				}
			}
		}

		return true;
	}
}
