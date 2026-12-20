<?php
declare( strict_types=1 );

namespace App\DB\Loader;

use App\Cache\ObjectCache;
use App\DB\Table\WndAnalyses;

/**
 * 浏览量统计表批量预取与单条读取。
 *
 * 与 MetaDataLoader / PostTermLoader 同口径：一条 IN 查询取回整批行，按 post_id
 * 写入 ObjectCache 请求内 store（只读写 runtime，由 Application::handle() 每请求
 * resetRuntime() 清空）；单条读取未命中时查一次并回填，避免半缓存重复查询。
 */
final class AnalysisLoader {
	/** 单条 IN 查询的 ID 上限。 */
	private const CHUNK_SIZE = 100;

	/** 请求内缓存组名，预热与单条读取共用同一处，避免两处硬编码漂移。 */
	private const CACHE_GROUP = 'wkr_analyses';

	private readonly WndAnalyses $analyses;

	public function __construct() {
		$this->analyses = new WndAnalyses();
	}

	/**
	 * 按文章 ID 列表批量预取统计行；调用方负责按缓存开关决定是否调用。
	 *
	 * @param array<int, int> $ids 文章 ID 列表。
	 * @return void 无返回值。
	 */
	public function prime( array $ids ): void {
		foreach ( array_chunk( $ids, static::CHUNK_SIZE ) as $chunk ) {
			$rows    = $this->analyses->queryByFieldIds( 'post_id', $chunk );
			$grouped = array();
			foreach ( $rows as $row ) {
				$grouped[ (int) $row['post_id'] ] = $row;
			}

			foreach ( $chunk as $id ) {
				ObjectCache::setRuntime( $id, static::CACHE_GROUP, $grouped[ $id ] ?? null );
			}
		}
	}

	/**
	 * 读取单篇文章的统计行；未预取时单查一次并回填。
	 *
	 * @param int $postId 文章 ID。
	 * @return ?array<string, mixed> 命中的行；未命中返回 null。
	 */
	public function getAnalysis( int $postId ): ?array {
		$found = false;
		$data  = ObjectCache::getRuntime( $postId, static::CACHE_GROUP, $found );

		if ( $found ) {
			return is_array( $data ) ? $data : null;
		}

		$row = $this->analyses->getBy( 'post_id', $postId );
		ObjectCache::setRuntime( $postId, static::CACHE_GROUP, $row );

		return $row;
	}
}
