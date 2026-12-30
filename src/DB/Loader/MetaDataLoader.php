<?php
declare( strict_types=1 );

namespace App\DB\Loader;

use App\Cache\Backend\CacheBackendFactory;
use App\Cache\ObjectCache;
use App\DB\Row;
use App\DB\Rows;
use InvalidArgumentException;

use function maybe_unserialize;

/**
 * 结果集的 meta 批量预取与按对象 ID 的持久缓存。
 *
 * 把 posts / users 共有的 meta 链路收在一处：一条 IN 查询取回整批数据，按对象 ID
 * 分组写进 ObjectCache，由 ObjectCache 统一维护请求内 L1 与持久层；写库成功后由
 * Rows 按对象 ID 精确删除对应组键。读取未命中时按 ID 单查一次并回填，
 * 避免部分对象已缓存、部分未缓存时反复单查。
 *
 * 本层只负责全量 meta 的存取，不做对外白名单收窄：公开哪些键由 API 出口按
 * wkr_posts_public_meta / wkr_users_public_meta 决定，前端模板自行取舍。
 * 外键名与缓存组名直接从注入的 Rows 子类读取（$idColumn 与 CACHE_GROUP），
 * 避免 Loader 与表类各维护一份组名导致写后失效漏清。
 */
final class MetaDataLoader {
	/** 单条 IN 查询的 ID 上限。 */
	private const CHUNK_SIZE = 100;

	private readonly Row $metas;

	/** 外键列名，如 user_id / post_id。 */
	private readonly string $field;

	/** ObjectCache 缓存组名。 */
	private readonly string $cacheGroup;

	/**
	 * @param Rows $metas 具体对象的 meta 数据访问类（如 UserMeta / PostMeta）。
	 * @throws InvalidArgumentException 表类未声明 idColumn 或 CACHE_GROUP。
	 */
	public function __construct( Rows $metas ) {
		$field = $metas->getIdColumn();
		$group = $metas->getObjectCacheGroup();

		if ( $field === '' || $group === '' ) {
			throw new InvalidArgumentException( 'MetaDataLoader requires a meta table with idColumn and CACHE_GROUP declared' );
		}

		$this->metas      = $metas->row;
		$this->field      = $field;
		$this->cacheGroup = $group;
	}

	/**
	 * 按 ID 列表批量预取 meta；调用方负责按缓存开关决定是否调用。
	 *
	 * 已命中缓存的 ID 不再查库，只对本批未命中的 ID 发 IN 查询并回填。
	 *
	 * @param array<int, int> $ids 对象 ID 列表。
	 * @return void 无返回值。
	 */
	public function prime( array $ids ): void {
		$ids = array_values( array_unique( $ids ) );
		if ( $ids === array() ) {
			return;
		}

		$cached = ObjectCache::getMultiple( $ids, $this->cacheGroup );
		$misses = array();

		foreach ( $ids as $id ) {
			if ( ! is_array( $cached[ $id ] ?? null ) ) {
				$misses[] = $id;
			}
		}

		$ttl = CacheBackendFactory::defaultTtl();

		foreach ( array_chunk( $misses, static::CHUNK_SIZE ) as $chunk ) {
			$grouped = $this->loadMetaRows( $chunk );
			$data    = array();

			foreach ( $chunk as $id ) {
				$data[ $id ] = $grouped[ $id ] ?? array();
			}

			ObjectCache::setMultiple( $data, $this->cacheGroup, $ttl );
		}
	}

	/**
	 * 读取一个对象的全部 meta；未预取时单查一次并回填。
	 *
	 * $key 为 null 返回整组映射，指定键时 $single 决定返回首个值还是值列表。
	 * 对外公开哪些键由 API 出口过滤，本层不做收窄。
	 *
	 * @param int      $id     对象 ID。
	 * @param ?string  $key    meta 键；null 表示读取全部。
	 * @param bool     $single 指定键时是否只返回首个值。
	 * @return mixed 整组映射、单个值或值列表。
	 */
	public function getMeta( int $id, ?string $key = null, bool $single = true ): mixed {
		$all = $this->getOrLoadMeta( $id );

		if ( $key === null ) {
			return $all;
		}

		$values = $all[ $key ] ?? array();

		return $single ? ( $values[0] ?? null ) : $values;
	}

	/**
	 * 读取单个对象的整组 meta，未命中时查库并回填。
	 *
	 * @param int $id 对象 ID。
	 * @return array<string, array<int, mixed>> meta_key => 值列表。
	 */
	private function getOrLoadMeta( int $id ): array {
		$found = false;
		$data  = ObjectCache::get( $id, $this->cacheGroup, $found );

		if ( $found ) {
			return is_array( $data ) ? $data : array();
		}

		$data = $this->loadMetaRows( array( $id ) )[ $id ] ?? array();
		ObjectCache::set( $id, $data, $this->cacheGroup, CacheBackendFactory::defaultTtl() );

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
