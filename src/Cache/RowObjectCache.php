<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Cache\CacheBackendFactory;
use App\Cache\ObjectCache;

/**
 * 行级精确持久缓存：按表声明的唯一身份等值读缓存整行，写时按旧行反推键逐键删除。
 *
 * 对齐插件 wnd WPDB_Row_Cache 的单行精确缓存口径：
 * - 只有查询条件字段集合与声明的身份字段完全一致且全为标量等值时才缓存，其余读不进本层；
 * - 键为 md5( json_encode( 字段排序且值转字符串的 where ) )，组为 row:表名；
 * - 不缓存空结果，新行插入不会让已有缓存变旧；
 * - 写后由调用方传入旧行与新行，按每个身份字段组合反推两行对应的全部缓存键并逐条删除；
 *   无法定位旧行的批量写由调用方调 flush() 整组清空兜底。
 *
 * 底层复用 ObjectCache（请求内 runtime + 可替换的持久化后端），后端不可用时自动退化为
 * 仅请求内缓存；列表查询的持久缓存仍由 QueryCache 按表代际处理，不进本层。
 */
final class RowObjectCache {

	/** @var array<int, array<int, string>> 归一后的身份字段组合，每项为字段名数组 */
	private array $identityFields;

	/** @var string 对象缓存组名 */
	private string $group;

	/**
	 * @param string $table 表名，不带 wp_ 前缀
	 * @param array<int, string|array<int, string>> $identityFields 身份字段（单字段或复合元组）
	 */
	public function __construct( string $table, array $identityFields ) {
		$this->group          = 'row:' . $table;
		$this->identityFields = array();

		foreach ( $identityFields as $spec ) {
			$fields = is_array( $spec ) ? array_values( $spec ) : array( $spec );
			if ( $fields !== array() ) {
				sort( $fields );
				$this->identityFields[] = $fields;
			}
		}
	}

	/**
	 * 判断条件是否构成声明的身份等值读；身份值须为合法 UTF-8，避免键编码失败。
	 * @param array<string, mixed> $where 查询或写条件
	 * @return bool 匹配任一身份字段组合返回 true
	 */
	public function matchesIdentity( array $where ): bool {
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
	 * 读整行缓存；未命中返回 null（本层不缓存空结果）。
	 * @param array<string, mixed> $where 身份等值条件
	 * @return ?array<string, mixed> 命中的行；未命中或条件不匹配返回 null
	 */
	public function get( array $where ): ?array {
		if ( ! $this->matchesIdentity( $where ) ) {
			return null;
		}

		$key = $this->key( $where );
		if ( $key === null ) {
			return null;
		}

		$found = false;
		$value = ObjectCache::get( $key, $this->group, $found );
		return $found && is_array( $value ) ? $value : null;
	}

	/**
	 * 写入整行缓存；仅身份等值读入缓存，过期时间取当前缓存配置，ttl 非正不写。
	 * @param array<string, mixed> $where 身份等值条件
	 * @param array<string, mixed> $row 命中的整行数据
	 * @return void 无返回值
	 */
	public function set( array $where, array $row ): void {
		if ( ! $this->matchesIdentity( $where ) || $row === array() ) {
			return;
		}

		$ttl = CacheBackendFactory::defaultTtl();
		if ( $ttl <= 0 ) {
			return;
		}

		$key = $this->key( $where );
		if ( $key === null ) {
			return;
		}

		ObjectCache::set( $key, $row, $this->group, $ttl );
	}

	/**
	 * 按旧行与新行的身份字段反推所有缓存键并逐条删除。
	 * 身份列被改写时，旧行清旧键、新行清新键，避免唯一值转移后留下脏缓存。
	 * @param array<string, mixed> $oldRow 写前读到的旧行
	 * @param array<string, mixed> $newRow 合并写入值后的新行
	 * @return void 无返回值
	 */
	public function deleteIdentityKeys( array $oldRow, array $newRow ): void {
		$keys = array_unique( array_merge( $this->identityKeys( $oldRow ), $this->identityKeys( $newRow ) ) );
		if ( $keys === array() ) {
			return;
		}

		ObjectCache::deleteMultiple( array_values( $keys ), $this->group );
	}

	/**
	 * 批量写无法定位旧行时清空本表精确行缓存。
	 * @return void 无返回值
	 */
	public function flush(): void {
		ObjectCache::flushGroup( $this->group );
	}

	/**
	 * 生成身份条件对应的缓存键：字段排序、值转字符串后 json 编码再 md5；编码失败返回 null。
	 * @param array<string, mixed> $where 身份等值条件
	 * @return ?string 缓存键；编码失败为 null
	 */
	private function key( array $where ): ?string {
		$payload = $this->encodeKey( $where );

		return $payload === null ? null : md5( $payload );
	}

	/**
	 * 根据一行数据生成该行在每个身份字段组合下对应的缓存键。
	 * @param array<string, mixed> $row 行数据
	 * @return array<int, string> 缓存键列表
	 */
	private function identityKeys( array $row ): array {
		$keys = array();
		foreach ( $this->identityFields as $spec ) {
			$where = array();
			foreach ( $spec as $field ) {
				if ( ! isset( $row[ $field ] ) || ! is_scalar( $row[ $field ] ) ) {
					continue 2;
				}
				$where[ $field ] = (string) $row[ $field ];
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
	 * @param array<string, mixed> $where 身份等值条件
	 * @return ?string JSON 串；编码失败为 null
	 */
	private function encodeKey( array $where ): ?string {
		ksort( $where );
		$normalized = array();
		foreach ( $where as $field => $value ) {
			$normalized[ $field ] = (string) $value;
		}

		$payload = json_encode( $normalized );

		return $payload === false ? null : $payload;
	}
}
