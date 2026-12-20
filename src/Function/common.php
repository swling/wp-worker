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
