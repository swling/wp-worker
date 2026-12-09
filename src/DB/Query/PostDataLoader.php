<?php
declare( strict_types=1 );

namespace App\DB\Query;

use App\Cache\ObjectCache;
use App\DB\Table\PostMeta;
use App\DB\Table\Wpdb;
use LogicException;

/**
 * posts 结果集的 meta / term 批量预取与读取。
 *
 * meta 的批量预取、请求内缓存与白名单收窄统一交给 MetaDataLoader；term 的链路
 * 因涉及三表联表（Row 单表基类覆盖不了）留在本类。两者共用同一套请求内缓存模式：
 * 只读写 runtime，不写 Redis，数据在单次请求内有效，由 Application::handle()
 * 每请求 resetRuntime() 清空；读取未命中时按 post_id 单查一次并回填。
 */
final class PostDataLoader {
	/** 单条 IN 查询的 ID 上限。 */
	private const CHUNK_SIZE = 100;

	private const TERM_GROUP = 'wkr_post_terms';

	private readonly Wpdb $wpdb;

	private readonly MetaDataLoader $metaLoader;

	/**
	 * 从 $GLOBALS['wpdb'] 取当前域名的连接：meta 走 Row 封装，term 联表仍需裸写。
	 */
	public function __construct() {
		global $wpdb;

		if ( ! $wpdb instanceof Wpdb ) {
			throw new LogicException( 'PostDataLoader 需要 $GLOBALS[\'wpdb\'] 已初始化为 Wpdb 实例' );
		}

		$this->wpdb       = $wpdb;
		$this->metaLoader = new MetaDataLoader( new PostMeta(), array(
			'field'       => 'post_id',
			'cache_group' => 'wkr_post_meta',
			'filter'      => 'wkr_posts_public_meta',
		) );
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
			$this->metaLoader->prime( $ids );
		}

		if ( ! empty( $args['update_post_term_cache'] ) ) {
			$this->primeTerms( $ids );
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
	public function terms( int $postId, ?string $taxonomy = null ): array {
		$all = $this->loadTerms( $postId );

		if ( $taxonomy === null ) {
			return $all;
		}

		return $all[ $taxonomy ] ?? array();
	}

	/**
	 * 读取一个 post 的公开 meta；未预取时单查一次并回填。
	 *
	 * 只返回 wkr_posts_public_meta 白名单内的键，整组为 meta_key => 值列表。
	 *
	 * @param int $postId 文章 ID。
	 * @return array<string, array<int, mixed>> 公开 meta 映射，无公开项时为空数组。
	 */
	public function meta( int $postId ): array {
		$meta = $this->metaLoader->meta( $postId );

		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * 给结果行挂上公开 meta / term，供接口直接输出。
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

			$row['meta']  = $this->metaLoader->meta( $id );
			$row['terms'] = $this->terms( $id );
		}

		unset( $row );

		return $rows;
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
