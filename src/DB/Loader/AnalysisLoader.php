<?php
declare( strict_types=1 );

namespace App\DB\Loader;

use App\DB\Table\WndAnalyses;

/**
 * 浏览量统计表批量预取与单条读取。
 *
 * 统一复用 WndAnalyses 的行级精确缓存：prime() 一条 IN 查询把整批行按身份
 * 填进 RowObjectCache（含 post_id 唯一键），getAnalysis() 按 post_id 读命中
 * 同一组键。浏览量写入尚未开发，后续经 WndAnalyses 写库时由 Row 按身份精确失效。
 */
final class AnalysisLoader {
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
		$this->analyses->primeRowsByIds( 'post_id', $ids );
	}

	/**
	 * 读取单篇文章的统计行；未预取时单查一次并回填行级缓存。
	 *
	 * @param int $postId 文章 ID。
	 * @return ?array<string, mixed> 命中的行；未命中返回 null。
	 */
	public function getAnalysis( int $postId ): ?array {
		return $this->analyses->getBy( 'post_id', $postId );
	}
}
