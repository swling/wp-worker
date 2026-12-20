<?php
declare( strict_types=1 );

namespace App\DB\Loader;

use App\Cache\ObjectCache;
use App\DB\Table\Wpdb;

/**
 * posts 结果集的 term 批量预取、请求内缓存与单条读取。
 *
 * 一条联表查询取回指定文章的 term（含 name / slug），按 post_id 与 taxonomy
 * 分组写进 ObjectCache 的请求内 store（只读写 runtime，不写 Redis，由
 * Application::handle() 每请求 resetRuntime() 清空）。读取未命中时按 ID 单查
 * 一次并回填，避免半缓存造成重复查询。与 meta 链路各自独立，只共用请求内
 * store，不依赖对象缓存的代际键。
 */
final class PostTermLoader {
	/** 单条 IN 查询的 ID 上限。 */
	private const CHUNK_SIZE = 100;

	/** ObjectCache 请求内缓存组名。 */
	private const TERM_GROUP = 'wkr_post_terms';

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
		foreach ( array_chunk( $ids, static::CHUNK_SIZE ) as $chunk ) {
			$grouped = $this->loadTermRows( $chunk );

			foreach ( $chunk as $id ) {
				ObjectCache::setRuntime( $id, static::TERM_GROUP, $grouped[ $id ] ?? array() );
			}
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
