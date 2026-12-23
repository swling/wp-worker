<?php
declare( strict_types=1 );

use App\DB\Loader\AnalysisLoader;
use App\Service\AttachmentService;

/**
 * 主题模板与接口共用的全局读取函数（跨领域，不按单一领域命名）。
 *
 * 这里只放薄封装：浏览量走 AnalysisLoader，附件 URL 走 AttachmentService；
 * 具体读取逻辑不在这里重复，与 PostsQuery 的预热共用同一份请求内缓存，
 * 列表查询预热后逐条调用直接命中。后续新增领域的全局读取函数也归到本文件。
 */

/**
 * 读取插件配置原数组：集中配置 option 名，供设置页原样回填与写入。
 * 业务代码不直接读原始键，统一走 App\Option\SiteOptions 的固定结构。
 *
 * @return array<string, mixed> 配置数组；option 不存在或值非数组时为空数组。
 */
function wkr_get_config(): array {
	$config = get_option( 'wnd', array() );

	return is_array( $config ) ? $config : array();
}

/**
 * 写入插件配置数组：与 wkr_get_config() 对称，调用方不感知存储键。
 *
 * @param array<string, mixed> $config 要写入的配置数组。
 * @return bool 写入是否成功；值未变时底层返回 false。
 */
function wkr_update_config( array $config ): bool {
	return update_option( 'wnd', $config, 'yes' );
}

/**
 * 读取文章浏览量；对齐插件 wnd_get_views() 的签名与默认值。
 *
 * @param int    $postId 文章 ID。
 * @param string $period 统计列名，默认 total_views。
 * @return int 浏览量；统计行或该列不存在时为 0。
 */
function wkr_get_views( int $postId, string $period = 'total_views' ): int {
	$row = ( new AnalysisLoader() )->getAnalysis( $postId );

	return $row === null ? 0 : (int) ( $row[ $period ] ?? 0 );
}

/**
 * 读取附件 URL；对齐插件 wnd_get_attachment_url()，过 wkr_attachment_url 钩子。
 *
 * @param int $attachmentId 附件记录 ID。
 * @return string 附件 URL；记录不存在或无文件路径时返回空串。
 */
function wkr_get_attachment_url( int $attachmentId ): string {
	// URL 的唯一实现在 AttachmentService：取行与拼 URL 不在这里重复，模板与接口共用同一条路径。
	return ( new AttachmentService() )->getAttachmentUrl( $attachmentId );
}

/**
 * 给一条列表结果行补展示字段：缩略图 URL 与浏览量。
 *
 * 由 PostDataLoader::attach() 在挂上该行 meta / terms 后、于同一遍循环内调用，
 * 接口列表与前端主题列表共用这一条路径，不各写一套。缩略图 ID 从 wnd_meta 的
 * _thumbnail_id 子键取（与插件 wnd_get_post_meta 同口径，非数字按未设置处理）。
 * 两个读取函数命中 PostsQuery 的预热缓存，逐条补字段不重复查库。
 *
 * @param array<string, mixed> $row 已挂 meta / terms 的 posts 结果行
 * @return array<string, mixed> 补好 thumbnail / total_views 的结果行
 */
function wkr_decorate_post_row( array $row ): array {
	$wndMeta     = $row['meta']['wnd_meta'][0] ?? null;
	$thumbnailId = 0;
	if ( is_array( $wndMeta ) ) {
		$thumbnailId = $wndMeta['_thumbnail_id'] ?? 0;
	}

	$row['thumbnail'] = '';
	if ( is_numeric( $thumbnailId ) && (int) $thumbnailId > 0 ) {
		$row['thumbnail'] = wkr_get_attachment_url( (int) $thumbnailId );
	}
	$row['total_views'] = wkr_get_views( (int) ( $row['ID'] ?? 0 ) );

	return $row;
}
