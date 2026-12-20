<?php
declare( strict_types=1 );

namespace App\DB\Loader;

use App\Cache\ObjectCache;
use App\DB\Row;
use InvalidArgumentException;

use function apply_filters;
use function maybe_unserialize;

/**
 * 结果集的 meta 批量预取、请求内缓存与对外白名单收窄。
 *
 * 把 posts / users 共有的 meta 链路收在一处：一条 IN 查询取回整批数据，按外键
 * 分组写进 ObjectCache 的请求内 store（只读写 runtime，不写 Redis，由
 * Application::handle() 每请求 resetRuntime() 清空）。读取未命中时按 ID 单查
 * 一次并回填，避免半缓存造成重复查询。
 *
 * 对外读取只返回白名单内的键：白名单由构造时传入的 filter 决定，默认空数组
 * 表示一个都不公开；底层数据不受影响，过滤只发生在读取出口。
 * 外键名、缓存组名与 filter 名由构造参数注入，供不同对象复用本类。
 */
final class MetaDataLoader {
	/** 单条 IN 查询的 ID 上限。 */
	private const CHUNK_SIZE = 100;

	private readonly Row $metas;

	/** 外键列名，如 user_id / post_id。 */
	private readonly string $field;

	/** ObjectCache 请求内缓存组名。 */
	private readonly string $cacheGroup;

	/** 公开 meta 白名单的 filter 名。 */
	private readonly string $filter;

	/** @var array<string, true>|null 已解析的公开 meta 白名单，null 表示尚未解析。 */
	private ?array $publicMetaKeys = null;

	/**
	 * @param Row $metas 具体对象的 meta 数据访问类（如 UserMeta / PostMeta）。
	 * @param array<string, mixed> $options field 外键名、cache_group 缓存组名、filter 过滤器名。
	 * @throws InvalidArgumentException 三个配置项缺失或非字符串。
	 */
	public function __construct( Row $metas, array $options ) {
		$field  = $options['field'] ?? null;
		$group  = $options['cache_group'] ?? null;
		$filter = $options['filter'] ?? null;

		if ( ! is_string( $field ) || $field === '' ) {
			throw new InvalidArgumentException( 'MetaDataLoader 的 field 必须是非空字符串' );
		}

		if ( ! is_string( $group ) || $group === '' ) {
			throw new InvalidArgumentException( 'MetaDataLoader 的 cache_group 必须是非空字符串' );
		}

		if ( ! is_string( $filter ) || $filter === '' ) {
			throw new InvalidArgumentException( 'MetaDataLoader 的 filter 必须是非空字符串' );
		}

		$this->metas      = $metas;
		$this->field      = $field;
		$this->cacheGroup = $group;
		$this->filter     = $filter;
	}

	/**
	 * 按 ID 列表批量预取 meta；调用方负责按缓存开关决定是否调用。
	 *
	 * @param array<int, int> $ids 对象 ID 列表。
	 * @return void 无返回值。
	 */
	public function prime( array $ids ): void {
		foreach ( array_chunk( $ids, static::CHUNK_SIZE ) as $chunk ) {
			$grouped = $this->loadMetaRows( $chunk );

			foreach ( $chunk as $id ) {
				ObjectCache::setRuntime( $id, $this->cacheGroup, $grouped[ $id ] ?? array() );
			}
		}
	}

	/**
	 * 读取一个对象的公开 meta；未预取时单查一次并回填。
	 *
	 * 只返回白名单内的键：白名单由 filter 决定，默认空数组表示一个都不公开。
	 * $key 为 null 返回收窄后的整组映射，指定键时 $single 决定返回首个值还是
	 * 值列表；不在白名单的键视为不存在。
	 *
	 * @param int      $id     对象 ID。
	 * @param ?string  $key    meta 键；null 表示读取全部公开项。
	 * @param bool     $single 指定键时是否只返回首个值。
	 * @return mixed 整组映射、单个值或值列表。
	 */
	public function meta( int $id, ?string $key = null, bool $single = true ): mixed {
		$all = array_intersect_key( $this->loadMeta( $id ), $this->publicMetaKeys() );

		if ( $key === null ) {
			return $all;
		}

		$values = $all[ $key ] ?? array();

		return $single ? ( $values[0] ?? null ) : $values;
	}

	/**
	 * 解析并缓存公开 meta 白名单，单个实例内只触发一次 filter。
	 *
	 * 回调可返回任意值，这里只取非空字符串作为 meta_key；默认空数组不公开任何项。
	 *
	 * @return array<string, true> meta_key => true 的映射，供 array_intersect_key 使用。
	 */
	private function publicMetaKeys(): array {
		if ( $this->publicMetaKeys !== null ) {
			return $this->publicMetaKeys;
		}

		$keys = apply_filters( $this->filter, array() );
		if ( ! is_array( $keys ) ) {
			$keys = array();
		}

		$allow = array();
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}

			if ( $key === '' ) {
				continue;
			}

			$allow[ $key ] = true;
		}

		return $this->publicMetaKeys = $allow;
	}

	/**
	 * 读取单个对象的整组 meta，未命中时查库并回填。
	 *
	 * @param int $id 对象 ID。
	 * @return array<string, array<int, mixed>> meta_key => 值列表。
	 */
	private function loadMeta( int $id ): array {
		$found = false;
		$data  = ObjectCache::getRuntime( $id, $this->cacheGroup, $found );

		if ( $found ) {
			return is_array( $data ) ? $data : array();
		}

		$data = $this->loadMetaRows( array( $id ) )[ $id ] ?? array();
		ObjectCache::setRuntime( $id, $this->cacheGroup, $data );

		return $data;
	}

	/**
	 * 一条 IN 查询取回指定对象的全部 meta，按外键与 meta_key 分组。
	 *
	 * @param array<int, int> $ids 对象 ID 列表。
	 * @return array<int, array<string, array<int, mixed>>> id => meta_key => 值列表。
	 */
	private function loadMetaRows( array $ids ): array {
		$rows = $this->metas->queryByFieldIds(
			$this->field,
			$ids,
			array(
				'columns' => array( $this->field, 'meta_key', 'meta_value' ),
				'order'   => 'ASC',
			)
		);

		$grouped = array();

		foreach ( $rows as $row ) {
			$id  = (int) $row[ $this->field ];
			$key = (string) $row['meta_key'];
			$grouped[ $id ][ $key ][] = maybe_unserialize( $row['meta_value'] );
		}

		return $grouped;
	}
}
