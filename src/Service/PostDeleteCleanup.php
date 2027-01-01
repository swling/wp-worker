<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\Comments;
use App\DB\Table\CommentMeta;
use App\DB\Table\Posts;
use App\DB\Table\WndAnalyses;
use App\DB\Table\WndAttachments;
use App\Service\AttachmentService;
use App\Service\PostPartitionWriter;

/**
 * 文章及其全部归属数据的删除收口：子 revision、附件、统计、评论、meta 与 term 关联。
 * 对外只提供 cleanup() 一个入口，由 PostService::delete() 在事务内调用，不自开事务。
 */
final class PostDeleteCleanup {
	/**
	 * 删除文章与其子 revision 的所有归属数据及 posts 行，返回主表受影响行数。
	 * 附件须在文章 wnd_meta 清空前删除，归属子键才能被定位；posts 行逐条删，
	 * 让 Row 删除钩子仍能拿到完整旧行。仅非副本查子级，避免异常父子环无限递归。
	 *
	 * @param int                  $postId 待删除文章 ID，作为清理与返回受影响行数的目标
	 * @param array<string, mixed> $post   已读出的文章行，取 post_type 决定是否收集子副本
	 * @return int 目标文章主表受影响行数，供 PostService::delete() 返回给调用方
	 */
	public function cleanup( int $postId, array $post ): int {
		$targetIds = array( $postId );
		if ( (string) $post['post_type'] !== 'revision' ) {
			$revisions = ( new Posts() )->select(
				array(
					'post_parent' => $postId,
					'post_type'   => 'revision',
				),
				array( 'ID' )
			);
			foreach ( $revisions as $revision ) {
				$targetIds[] = (int) $revision['ID'];
			}
		}

		$partitions = new PostPartitionWriter();
		$posts      = new Posts();
		$affected   = 0;
		foreach ( $targetIds as $id ) {
			$this->deleteAttachments( $id );
			$this->clearAnalysis( $id );
			$this->clearComments( $id );
			$partitions->clearPartitions( $id );

			$deleted = $posts->delete( array( 'ID' => $id ) );
			if ( $id === $postId ) {
				$affected = $deleted;
			}
		}

		return $affected;
	}

	/**
	 * 删除归属文章的附件记录、物理文件与归属 wnd_meta 子键。
	 * 逐条经 AttachmentService 删除，让 Row 的 wkr_before_attachment_delete
	 * 通知存储驱动清理远端文件。
	 *
	 * @param int $postId 目标文章或副本 ID，用于按 post_id 查出全部归属附件
	 * @return void 直接写库并触发附件删除钩子，供 cleanup() 在事务内完成附件清理
	 */
	private function deleteAttachments( int $postId ): void {
		$rows    = ( new WndAttachments() )->select( array( 'post_id' => $postId ), array( 'ID' ) );
		$service = new AttachmentService();
		foreach ( $rows as $row ) {
			$service->deleteAttachment( (int) $row['ID'] );
		}
	}

	/**
	 * 删除文章的浏览统计数据。
	 * 显式清理而不依赖 wnd_analyses 的外键级联：该外键硬编码 wp_posts，
	 * 非默认表前缀下不会生效。
	 *
	 * @param int $postId 目标文章或副本 ID，用于按 post_id 定位唯一统计行
	 * @return void 直接写库，供 cleanup() 一并清理统计记录
	 */
	private function clearAnalysis( int $postId ): void {
		( new WndAnalyses() )->delete( array( 'post_id' => $postId ) );
	}

	/**
	 * 删除文章的全部评论及其 meta。
	 * 先按评论 ID 批量清 commentmeta，再按 comment_post_ID 删评论，
	 * 避免主评论删完后留下无法按文章定位的孤儿 meta 行。
	 *
	 * @param int $postId 目标文章或副本 ID，用于查出关联评论并批量定位其 meta
	 * @return void 直接写库，供 cleanup() 一并清理评论数据
	 */
	private function clearComments( int $postId ): void {
		$rows = ( new Comments() )->select( array( 'comment_post_ID' => $postId ), array( 'comment_ID' ) );
		if ( $rows === array() ) {
			return;
		}

		$commentIds = array_map( static fn ( array $row ): int => (int) $row['comment_ID'], $rows );
		( new CommentMeta() )->delete( array( 'comment_id' => $commentIds ) );
		( new Comments() )->delete( array( 'comment_post_ID' => $postId ) );
	}
}
