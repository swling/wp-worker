<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\Posts;

/**
 * 文章 slug 唯一化：按内容类型检查占用并追加递增后缀，受 post_name 的 varchar(200) 列宽约束。
 * 命名空间与详情路由的 post_type + post_name 查询、Posts 行缓存身份键保持一致。
 */
final class PostSlugGenerator {
	/**
	 * 按内容类型生成未被占用的 slug，冲突时追加递增后缀，不因父级不同而放行重复 slug。
	 *
	 * @param string $slug      清洗后的候选 slug，作为唯一化基串并按剩余列宽截断
	 * @param string $postType  决定详情 URL 第一段与查询命名空间的内容类型
	 * @param int    $excludeId 排除的文章 ID，新建时为 0，用于更新时保留自身 slug
	 * @return string 可直接写入 post_name 的唯一 slug，空基串返回空串交由调用方决定回落
	 */
	public function buildUniqueSlug( string $slug, string $postType, int $excludeId ): string {
		if ( $slug === '' ) {
			return '';
		}

		$candidate = static::truncateSlugChars( $slug, 200 );
		$suffix    = 2;
		while ( $this->slugExists( $candidate, $postType, $excludeId ) ) {
			$candidate = static::truncateSlugChars( $slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
			++$suffix;
		}

		return $candidate;
	}

	/**
	 * 按字符截断 slug，避免追加后缀后超出 post_name 的 varchar(200) 列宽。
	 *
	 * @param string $slug      待截断的合法 UTF-8 slug，按字符而非字节截取以免切碎中文
	 * @param int    $maxLength 为后缀预留后允许保留的字符数，用于约束 varchar(200) 列宽
	 * @return string 可直接拼接后缀或入库的 slug，未超长时原样返回
	 */
	private static function truncateSlugChars( string $slug, int $maxLength ): string {
		if ( preg_match( '/^.{' . $maxLength . '}/us', $slug, $matches ) === 1 ) {
			return $matches[0];
		}

		return $slug;
	}

	/**
	 * 查询同内容类型下是否存在指定 slug；详情页路由只按类型与 slug 定位，不含父级。
	 *
	 * @param string $slug      待判定的候选 slug，与类型共同组成路由查询条件
	 * @param string $postType  限定查询命名空间的内容类型，避免跨类型误判占用
	 * @param int    $excludeId 排除的文章 ID，更新时保留自身 slug 不被判为冲突
	 * @return bool 已占用返回 true，供调用方追加递增后缀重试
	 */
	private function slugExists( string $slug, string $postType, int $excludeId ): bool {
		$where = array(
			'post_name' => $slug,
			'post_type' => $postType,
		);
		if ( $excludeId > 0 ) {
			$where['ID[!]'] = $excludeId;
		}

		return ( new Posts() )->count( $where ) > 0;
	}
}
