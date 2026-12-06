<?php
declare( strict_types=1 );

namespace App\WP\Query;

use App\Cache\ObjectCache;
use App\WP\DB\Wpdb;
use LogicException;

use function maybe_unserialize;

/**
 * posts 结果集的 meta / term 批量预取与读取。
 *
 * 批量查 posts 后逐条读 meta / term 会形成 N+1；本类用一条 IN 查询取回整批数据，
 * 按 post_id 分组写进 ObjectCache 的请求内 store。只读写 runtime，不写 Redis：
 * 数据在单次请求内有效，由 Application::handle() 每请求 resetRuntime() 清空。
 * 读取未命中时按 post_id 单查一次并回填，避免半缓存造成后续重复查询。
 */
final class PostDataLoader {
	/** 请求内缓存组名，避开 WP 的 post_meta / {$taxonomy}_relationships 键格式。 */
	private const META_GROUP = 'wpapi_post_meta';

	private const TERM_GROUP = 'wpapi_post_terms';

	/** 单条 IN 查询的 ID 上限。 */
	private const CHUNK_SIZE = 100;

	private readonly Wpdb $wpdb;

	/**
	 * 从 $GLOBALS['wpdb'] 取当前域名的连接，与 Row 的取连接方式一致。
	 */
	public function __construct() {
		global $wpdb;

		if ( ! $wpdb instanceof Wpdb ) {
			throw new LogicException( 'PostDataLoader 需要 $GLOBALS[\'wpdb\'] 已初始化为 Wpdb 实例' );
		}

		$this->wpdb = $wpdb;
	}

	/**
	 * 按查询参数与结果行批量预取 meta / term；三个开关任一关闭即跳过对应部分。
	 *
	 * @param array<int, array<string, mixed>> $rows 结果钩子改写后的最终行。
	 * @param array<string, mixed>             $args 已合并默认值的查询参数。
	 * @return void 无返回值。
	 */
	public function prime( array $rows, array $args ): void {
		if ( empty( $args['cache_results'] ) ) {
			return;
		}

		$ids = array();

		foreach ( $rows as $row ) {
			$id = (int) ( $row['ID'] ?? 0 );

			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		if ( $ids === array() ) {
			return;
		}

		if ( ! empty( $args['update_post_meta_cache'] ) ) {
			$this->primeMeta( $ids );
		}

		if ( ! empty( $args['update_post_term_cache'] ) ) {
			$this->primeTerms( $ids );
		}
	}

	/**
	 * 读取一个 post 的 meta；未预取时单查一次并回填。
	 *
	 * $key 为 null 返回整组映射 meta_key => 值列表；指定键时 $single 决定
	 * 返回首个值还是值列表。未命中的键返回 null 或空数组，可据此判断「不存在」。
	 *
	 * @param int      $postId 文章 ID。
	 * @param ?string  $key    meta 键；null 表示读取全部。
	 * @param bool     $single 指定键时是否只返回首个值。
	 * @return mixed 整组映射、单个值或值列表。
	 */
	public function meta( int $postId, ?string $key = null, bool $single = true ): mixed {
		$all = $this->loadMeta( $postId );

		if ( $key === null ) {
			return $all;
		}

		$values = $all[ $key ] ?? array();

		return $single ? ( $values[0] ?? null ) : $values;
	}

	/**
	 * 读取一个 post 的 term ID；未预取时单查一次并回填。
	 *
	 * $taxonomy 为 null 返回整组映射 taxonomy => term_id 列表；指定分类法时只返回该组。
	 *
	 * @param int     $postId   文章 ID。
	 * @param ?string $taxonomy 分类法名；null 表示读取全部。
	 * @return array<int, int>|array<string, array<int, int>> term_id 列表或整组映射。
	 */
	public function terms( int $postId, ?string $taxonomy = null ): array {
		$all = $this->loadTerms( $postId );

		if ( $taxonomy === null ) {
			return $all;
		}

		return $all[ $taxonomy ] ?? array();
	}

	/**
	 * 写入或删除 meta / term 后丢弃该 post 的请求内数据，避免同请求内读到旧值。
	 *
	 * @param int $postId 文章 ID。
	 * @return void 无返回值。
	 */
	public function forget( int $postId ): void {
		ObjectCache::delete( $postId, static::META_GROUP );
		ObjectCache::delete( $postId, static::TERM_GROUP );
	}

	/**
	 * 给结果行挂上 meta / term，供接口直接输出。
	 *
	 * 默认开关下 prime() 已把数据放进请求内 store，这里只读内存；若调用方关闭了
	 * 预热开关，读取会按 post 单查并回填，输出契约不随缓存开关变化。
	 * 已存在的 meta / terms 键会被覆盖，避免调用方误认为命中了旧数据。
	 *
	 * @param array<int, array<string, mixed>> $rows 查询结果行。
	 * @return array<int, array<string, mixed>> 附加了 meta / terms 的结果行。
	 */
	public function attach( array $rows ): array {
		foreach ( $rows as &$row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$id = (int) ( $row['ID'] ?? 0 );

			if ( $id < 1 ) {
				continue;
			}

			$row['meta']  = $this->meta( $id );
			$row['terms'] = $this->terms( $id );
		}

		unset( $row );

		return $rows;
	}

	/**
	 * 批量写入 meta 请求内缓存，无 meta 的 post 也写入空数组占位。
	 *
	 * @param array<int, int> $ids 文章 ID 列表。
	 * @return void 无返回值。
	 */
	private function primeMeta( array $ids ): void {
		foreach ( array_chunk( $ids, static::CHUNK_SIZE ) as $chunk ) {
			$grouped = $this->loadMetaRows( $chunk );

			foreach ( $chunk as $id ) {
				ObjectCache::setRuntime( $id, static::META_GROUP, $grouped[ $id ] ?? array() );
			}
		}
	}

	/**
	 * 批量写入 term 请求内缓存，无 term 的 post 也写入空数组占位。
	 *
	 * @param array<int, int> $ids 文章 ID 列表。
	 * @return void 无返回值。
	 */
	private function primeTerms( array $ids ): void {
		foreach ( array_chunk( $ids, static::CHUNK_SIZE ) as $chunk ) {
			$grouped = $this->loadTermRows( $chunk );

			foreach ( $chunk as $id ) {
				ObjectCache::setRuntime( $id, static::TERM_GROUP, $grouped[ $id ] ?? array() );
			}
		}
	}

	/**
	 * 读取单个 post 的整组 meta，未命中时查库并回填。
	 *
	 * @param int $postId 文章 ID。
	 * @return array<string, array<int, mixed>> meta_key => 值列表。
	 */
	private function loadMeta( int $postId ): array {
		$found = false;
		$data  = ObjectCache::getRuntime( $postId, static::META_GROUP, $found );

		if ( $found ) {
			return is_array( $data ) ? $data : array();
		}

		$data = $this->loadMetaRows( array( $postId ) )[ $postId ] ?? array();
		ObjectCache::setRuntime( $postId, static::META_GROUP, $data );

		return $data;
	}

	/**
	 * 读取单个 post 的整组 term，未命中时查库并回填。
	 *
	 * @param int $postId 文章 ID。
	 * @return array<string, array<int, int>> taxonomy => term_id 列表。
	 */
	private function loadTerms( int $postId ): array {
		$found = false;
		$data  = ObjectCache::getRuntime( $postId, static::TERM_GROUP, $found );

		if ( $found ) {
			return is_array( $data ) ? $data : array();
		}

		$data = $this->loadTermRows( array( $postId ) )[ $postId ] ?? array();
		ObjectCache::setRuntime( $postId, static::TERM_GROUP, $data );

		return $data;
	}

	/**
	 * 一条 IN 查询取回指定 post 的全部 meta，按 post_id 与 meta_key 分组。
	 *
	 * @param array<int, int> $ids 文章 ID 列表。
	 * @return array<int, array<string, array<int, mixed>>> post_id => meta_key => 值列表。
	 */
	private function loadMetaRows( array $ids ): array {
		$sql = 'SELECT post_id, meta_key, meta_value FROM ' . $this->wpdb->postmeta
			. ' WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')'
			. ' ORDER BY meta_id';

		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $ids ), ARRAY_A );

		$grouped = array();

		foreach ( $rows as $row ) {
			$postId = (int) $row['post_id'];
			$key    = (string) $row['meta_key'];
			$grouped[ $postId ][ $key ][] = maybe_unserialize( $row['meta_value'] );
		}

		return $grouped;
	}

	/**
	 * 一条 IN 查询取回指定 post 的全部 term，按 post_id 与 taxonomy 分组。
	 *
	 * @param array<int, int> $ids 文章 ID 列表。
	 * @return array<int, array<string, array<int, int>>> post_id => taxonomy => term_id 列表。
	 */
	private function loadTermRows( array $ids ): array {
		$sql = 'SELECT tr.object_id, tt.taxonomy, tt.term_id'
			. ' FROM ' . $this->wpdb->term_relationships . ' tr'
			. ' INNER JOIN ' . $this->wpdb->term_taxonomy . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id'
			. ' WHERE tr.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';

		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $ids ), ARRAY_A );

		$grouped = array();

		foreach ( $rows as $row ) {
			$postId   = (int) $row['object_id'];
			$taxonomy = (string) $row['taxonomy'];
			$grouped[ $postId ][ $taxonomy ][] = (int) $row['term_id'];
		}

		return $grouped;
	}
}
