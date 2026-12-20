<?php
declare( strict_types=1 );

namespace App\DB\Loader;

use App\DB\Table\PostMeta;
use App\DB\Table\Wpdb;
use LogicException;
use function wkr_decorate_post_row;

/**
 * posts 结果集的 meta / term 预取编排与附加。
 *
 * meta 与 term 各自的数据访问独立：meta 委托 MetaDataLoader，term 委托
 * PostTermLoader。本类只负责从结果行提取 ID、按缓存开关分派预取、把两种数据
 * 一起挂到结果行，以及给详情页提供单条读取入口。
 */
final class PostDataLoader {
	private readonly MetaDataLoader $metaLoader;

	private readonly PostTermLoader $termLoader;

	/**
	 * 从 $GLOBALS['wpdb'] 取当前域名的连接，先校验再交给 term loader 复用。
	 */
	public function __construct() {
		global $wpdb;

		if ( ! $wpdb instanceof Wpdb ) {
			throw new LogicException( 'PostDataLoader 需要 $GLOBALS[\'wpdb\'] 已初始化为 Wpdb 实例' );
		}

		$this->metaLoader = new MetaDataLoader( new PostMeta(), array(
			'field'       => 'post_id',
			'cache_group' => 'wkr_post_meta',
			'filter'      => 'wkr_posts_public_meta',
		) );
		$this->termLoader = new PostTermLoader( $wpdb );
	}

	/**
	 * 按结果行批量预取公开 meta；调用方自行判断是否预热。
	 *
	 * @param array<int, array<string, mixed>> $rows 结果钩子改写后的最终行。
	 * @return void 无返回值。
	 */
	public function primeMeta( array $rows ): void {
		$ids = $this->getPostIds( $rows );

		if ( $ids !== array() ) {
			$this->metaLoader->prime( $ids );
		}
	}

	/**
	 * 按结果行批量预取 term；调用方自行判断是否预热。
	 *
	 * @param array<int, array<string, mixed>> $rows 结果钩子改写后的最终行。
	 * @return void 无返回值。
	 */
	public function primeTerms( array $rows ): void {
		$ids = $this->getPostIds( $rows );

		if ( $ids !== array() ) {
			$this->termLoader->prime( $ids );
		}
	}

	/**
	 * 读取一个 post 的公开 meta；未预取时单查一次并回填。
	 *
	 * 只返回 wkr_posts_public_meta 白名单内的键，整组为 meta_key => 值列表。
	 *
	 * @param int $postId 文章 ID。
	 * @return array<string, array<int, mixed>> 公开 meta 映射，无公开项时为空数组。
	 */
	public function getMeta( int $postId ): array {
		$meta = $this->metaLoader->meta( $postId );

		return is_array( $meta ) ? $meta : array();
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
		return $this->termLoader->getTerms( $postId, $taxonomy );
	}

	/**
	 * 给结果行挂上公开 meta / term 与列表展示字段（缩略图 / 浏览量），供接口与模板直接输出。
	 *
	 * 四类字段在同一遍循环内补齐：先挂 meta / terms，再由 wkr_decorate_post_row() 从
	 * 刚挂好的 meta 读 _thumbnail_id 补 thumbnail、并补 total_views。默认开关下 prime()
	 * 已把数据放进请求内 store，这里只读内存；若调用方关闭预热开关，读取会按 post 单查
	 * 并回填，输出契约不随缓存开关变化。已存在的同名键会被覆盖，避免命中旧数据。
	 *
	 * @param array<int, array<string, mixed>> $rows 查询结果行。
	 * @return array<int, array<string, mixed>> 附加了 meta / terms / thumbnail / total_views 的结果行。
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
			$row['terms'] = $this->termLoader->getTerms( $id );
			$row         = wkr_decorate_post_row( $row );
		}

		unset( $row );

		return $rows;
	}

	/**
	 * 从结果行提取文章 ID，供两个预热入口共用。
	 *
	 * @param array<int, array<string, mixed>> $rows 结果行。
	 * @return array<int, int> 正整数文章 ID 列表。
	 */
	private function getPostIds( array $rows ): array {
		$ids = array();

		foreach ( $rows as $row ) {
			$id = (int) ( $row['ID'] ?? 0 );

			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}
}
