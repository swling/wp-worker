<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\Terms;
use App\Service\TermFields;

/**
 * 分类项 slug 唯一化：按分类法检查占用并追加递增后缀，受 terms.slug 的 varchar(200) 列宽约束。
 * 字符清洗与列宽截断在 TermFields，本类只负责查库去重与后缀拼接。
 */
final class TermSlugGenerator {
	/**
	 * 在同一分类法内生成未被占用的 slug，冲突时截断并追加递增后缀，结果不超过列宽。
	 *
	 * @param string $slug     已清洗的候选 slug，作为唯一化基串并按剩余列宽截断
	 * @param string $taxonomy 分类法名，限定查重范围避免跨分类法误判占用
	 * @return string 可直接写入 terms.slug 的唯一 slug，空基串返回空串交由调用方决定回落
	 */
	public function buildUniqueSlug( string $slug, string $taxonomy ): string {
		if ( $slug === '' ) {
			return '';
		}

		$candidate = TermFields::truncateSlug( $slug, TermFields::SLUG_MAX_LENGTH );
		$suffix    = 2;
		while ( ( new Terms() )->getBySlug( $taxonomy, $candidate ) !== null ) {
			$tail      = '-' . $suffix;
			$candidate = TermFields::truncateSlug( $slug, TermFields::SLUG_MAX_LENGTH - strlen( $tail ) ) . $tail;
			++$suffix;
		}

		return $candidate;
	}
}
