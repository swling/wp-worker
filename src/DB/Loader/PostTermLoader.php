<?php
declare( strict_types=1 );

namespace App\DB\Loader;

use App\Cache\Backend\CacheBackendFactory;
use App\Cache\Invalidator;
use App\Cache\ObjectCache;
use App\DB\Table\Wpdb;

/**
 * posts 结果集的 term 批量预取、持久化缓存与单条读取。
 *
 * 一条联表查询取回指定文章的 term（含 name / slug），按 post_id 与 taxonomy
 * 分组写进 ObjectCache；缓存组名附三张 term 表的代际值，任一表写入后自然不命中，
 * 旧条目等 TTL 回收。读取未命中时按 ID 单查一次并回填，避免部分文章已缓存、部分未缓存时反复单查。
 */
final class PostTermLoader {
	/** 单条 IN 查询的 ID 上限。 */
	private const CHUNK_SIZE = 100;

	/** ObjectCache 缓存组名前缀。 */
	private const TERM_GROUP = 'wkr_post_terms';

	/** 联表结果依赖的表，任一表代际变化即令整组缓存失效。 */
	private const CACHE_TABLES = array( 'term_relationships', 'term_taxonomy', 'terms' );

	private readonly Wpdb $wpdb;

	/**
	 * @param Wpdb $wpdb 已按当前请求配置初始化的数据库访问类。
	 */
	public function __construct( Wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * 按文章 ID 列表批量预取 term；调用方负责按缓存开关决定是否调用。
	 *
	 * 无 term 的文章也写入空数组占位，避免后续读取按 ID 单查。
	 *
	 * @param array<int, int> $ids 文章 ID 列表。
	 * @return void 无返回值。
	 */
	public function prime( array $ids ): void {
		$ids = array_values( array_unique( $ids ) );
		if ( $ids === array() ) {
			return;
		}

		$group = static::getCacheGroup();
		if ( $group === '' ) {
			return;
		}

		$cached = ObjectCache::getMultiple( $ids, $group );
		$misses = array();

		foreach ( $ids as $id ) {
			if ( ! is_array( $cached[ $id ] ?? null ) ) {
				$misses[] = $id;
			}
		}

		$ttl = CacheBackendFactory::defaultTtl();

		foreach ( array_chunk( $misses, static::CHUNK_SIZE ) as $chunk ) {
			$grouped = $this->loadTermRows( $chunk );
			$data    = array();

			foreach ( $chunk as $id ) {
				$data[ $id ] = $grouped[ $id ] ?? array();
			}

			ObjectCache::setMultiple( $data, $group, $ttl );
		}
	}

	/**
	 * 读取一个 post 的 term ID；未预取时单查一次并回填。
	 *
	 * $taxonomy 为 null 返回整组映射 taxonomy => term 列表；指定分类法时只返回该组。
	 * 每个 term 含 term_id、name、slug 三个字段。
	 *
	 * @param int     $postId   文章 ID。
	 * @param ?string $taxonomy 分类法名；null 表示读取全部。
	 * @return array<int, array{term_id: int, name: string, slug: string}>|array<string, array<int, array{term_id: int, name: string, slug: string}>> term 列表或整组映射。
	 */
	public function getTerms( int $postId, ?string $taxonomy = null ): array {
		$all = $this->loadTerms( $postId );

		if ( $taxonomy === null ) {
			return $all;
		}

		return $all[ $taxonomy ] ?? array();
	}

	/**
	 * 读取单个 post 的整组 term，未命中时查库并回填。
	 *
	 * @param int $postId 文章 ID。
	 * @return array<string, array<int, array{term_id: int, name: string, slug: string}>> taxonomy => term 列表。
	 */
	private function loadTerms( int $postId ): array {
		$group = static::getCacheGroup();

		if ( $group !== '' ) {
			$found = false;
			$data  = ObjectCache::get( $postId, $group, $found );

			if ( $found ) {
				return is_array( $data ) ? $data : array();
			}
		}

		$data = $this->loadTermRows( array( $postId ) )[ $postId ] ?? array();

		if ( $group !== '' ) {
			ObjectCache::set( $postId, $data, $group, CacheBackendFactory::defaultTtl() );
		}

		return $data;
	}

	/**
	 * 拼出带三表代际的缓存组名；任一表代际读取失败时返回空串跳过缓存。
	 *
	 * @return string 缓存组名；不可用时为空串。
	 */
	private static function getCacheGroup(): string {
		$generations = array();

		foreach ( static::CACHE_TABLES as $table ) {
			$generation = Invalidator::getTableGeneration( $table );
			if ( $generation === null ) {
				return '';
			}
			$generations[] = $generation;
		}

		return static::TERM_GROUP . ':' . implode( '.', $generations );
	}

	/**
	 * 一条 IN 查询取回指定 post 的全部 term（含 name / slug），按 post_id 与 taxonomy 分组。
	 *
	 * @param array<int, int> $ids 文章 ID 列表。
	 * @return array<int, array<string, array<int, array{term_id: int, name: string, slug: string}>>> post_id => taxonomy => term 列表。
	 */
	private function loadTermRows( array $ids ): array {
		$sql = 'SELECT tr.object_id, tt.taxonomy, t.term_id, t.name, t.slug'
			. ' FROM ' . $this->wpdb->term_relationships . ' tr'
			. ' INNER JOIN ' . $this->wpdb->term_taxonomy . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id'
			. ' INNER JOIN ' . $this->wpdb->terms . ' t ON t.term_id = tt.term_id'
			. ' WHERE tr.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';

		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $ids ), ARRAY_A );

		$grouped = array();

		foreach ( $rows as $row ) {
			$postId   = (int) $row['object_id'];
			$taxonomy = (string) $row['taxonomy'];
			$grouped[ $postId ][ $taxonomy ][] = array(
				'term_id' => (int) $row['term_id'],
				'name'    => (string) $row['name'],
				'slug'    => (string) $row['slug'],
			);
		}

		return $grouped;
	}
}
