<?php
declare( strict_types=1 );

namespace App\DB\Loader;

use App\Cache\ObjectCache;
use App\DB\Row;
use InvalidArgumentException;

use function maybe_unserialize;

/**
 * 结果集的 meta 批量预取与请求内缓存。
 *
 * 把 posts / users 共有的 meta 链路收在一处：一条 IN 查询取回整批数据，按外键
 * 分组写进 ObjectCache 的请求内 store（只读写 runtime，不写 Redis，由
 * Application::handle() 每请求 resetRuntime() 清空）。读取未命中时按 ID 单查
 * 一次并回填，避免半缓存造成重复查询。
 *
 * 本层只负责全量 meta 的存取，不做对外白名单收窄：公开哪些键由 API 出口按
 * wkr_posts_public_meta / wkr_users_public_meta 决定，前端模板自行取舍。
 * 外键名与缓存组名由构造参数注入，供不同对象复用本类。
 */
final class MetaDataLoader {
	/** 单条 IN 查询的 ID 上限。 */
	private const CHUNK_SIZE = 100;

	private readonly Row $metas;

	/** 外键列名，如 user_id / post_id。 */
	private readonly string $field;

	/** ObjectCache 请求内缓存组名。 */
	private readonly string $cacheGroup;

	/**
	 * @param Row $metas 具体对象的 meta 数据访问类（如 UserMeta / PostMeta）。
	 * @param array<string, mixed> $options field 外键名、cache_group 缓存组名。
	 * @throws InvalidArgumentException 两个配置项缺失或非字符串。
	 */
	public function __construct( Row $metas, array $options ) {
		$field = $options['field'] ?? null;
		$group = $options['cache_group'] ?? null;

		if ( ! is_string( $field ) || $field === '' ) {
			throw new InvalidArgumentException( 'MetaDataLoader 的 field 必须是非空字符串' );
		}

		if ( ! is_string( $group ) || $group === '' ) {
			throw new InvalidArgumentException( 'MetaDataLoader 的 cache_group 必须是非空字符串' );
		}

		$this->metas      = $metas;
		$this->field      = $field;
		$this->cacheGroup = $group;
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
	public function meta( int $id, ?string $key = null, bool $single = true ): mixed {
		$all = $this->loadMeta( $id );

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
