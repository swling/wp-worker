<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\WndAttachments;
use App\Service\AttachmentService;
use function get_post_meta;

/**
 * 修订恢复时的附件归属对齐：清理原文被顶替的封面附件，把副本名下附件迁到原文。
 * 由 PostService::restoreRevision() 在事务内调用，不自开事务。
 */
final class PostAttachmentMigrator {
	/**
	 * 按副本 meta 快照把附件归属对齐到原文，供审核恢复在删除副本前调用。
	 * 先删原文被顶替的封面附件，再迁移副本附件归属：删旧附件会清原文 wnd_meta
	 * 子键，若放在整组替换 meta 之后会误删刚写回的新归属。
	 * meta_key 为空的正文内图片不自动删，避免误删正文仍可能引用的文件。
	 *
	 * @param int                  $sourcePostId 原文 ID，作为附件迁移的目标归属
	 * @param int                  $revisionId   副本 ID，作为副本附件的原归属
	 * @param array<string, mixed> $revisionMeta 副本完整 meta 快照，用于判定原文哪些封面键已被顶替
	 * @return void 直接写库，供调用方在删除副本前完成附件归属对齐
	 */
	public static function migrate( int $sourcePostId, int $revisionId, array $revisionMeta ): void {
		$sourceWndMeta   = get_post_meta( $sourcePostId, 'wnd_meta' );
		$revisionWndMeta = is_array( $revisionMeta['wnd_meta'] ?? null ) ? $revisionMeta['wnd_meta'] : array();
		if ( is_array( $sourceWndMeta ) ) {
			static::deleteReplacedCovers( $sourcePostId, $sourceWndMeta, $revisionWndMeta );
		}

		static::moveRevisionAttachments( $sourcePostId, $revisionId );
	}

	/**
	 * 删除原文上已被副本 wnd_meta 顶替或改动的封面附件。
	 * 只按 WndAttachments 已登记的 post_id + meta_key 判定归属，与公开写接口的附件键保护同口径，
	 * 避免 wnd_meta 里的数字业务子键碰巧等于某个附件 ID 时误删无关附件。
	 * 经 AttachmentService 删除，让 wkr_before_attachment_delete 通知存储驱动清远端文件，
	 * 并对称清理原文 wnd_meta 子键。
	 *
	 * @param int                  $sourcePostId    原文 ID，用于查出登记在原文名下的附件归属键
	 * @param array<string, mixed> $sourceWndMeta   原文 wnd_meta 子键映射，用于核对归属键仍指向登记的附件
	 * @param array<string, mixed> $revisionWndMeta 副本 wnd_meta 子键映射，用于判定哪些键已被顶替
	 * @return void 直接写库，供 migrate() 在整组替换 meta 前清理旧附件
	 */
	private static function deleteReplacedCovers( int $sourcePostId, array $sourceWndMeta, array $revisionWndMeta ): void {
		$rows    = ( new WndAttachments() )->select( array( 'post_id' => $sourcePostId ), array( 'ID', 'meta_key' ) );
		$service = new AttachmentService();
		foreach ( $rows as $row ) {
			$key = (string) ( $row['meta_key'] ?? '' );
			if ( $key === '' ) {
				continue;
			}

			$attachmentId = (int) ( $row['ID'] ?? 0 );
			if ( $attachmentId <= 0 ) {
				continue;
			}

			$sourceValue = $sourceWndMeta[ $key ] ?? null;
			if ( ! is_scalar( $sourceValue ) || (string) $sourceValue !== (string) $attachmentId ) {
				continue;
			}

			$revisionValue = $revisionWndMeta[ $key ] ?? null;
			if ( is_scalar( $revisionValue ) && (string) $revisionValue === (string) $attachmentId ) {
				continue;
			}

			$service->deleteAttachment( $attachmentId );
		}
	}

	/**
	 * 把副本名下全部附件行改挂到原文。
	 * 逐条按主键更新，让 Row 保留行级精确缓存失效与完整更新钩子载荷；
	 * meta_key 为空的正文内图片同样迁移，不在此处删除。
	 *
	 * @param int $sourcePostId 原文 ID，作为迁移后附件的 post_id
	 * @param int $revisionId   副本 ID，用于查出其名下全部附件
	 * @return void 直接写库，供 migrate() 在删除副本前转移附件归属
	 */
	private static function moveRevisionAttachments( int $sourcePostId, int $revisionId ): void {
		$attachments = new WndAttachments();
		$rows        = $attachments->select( array( 'post_id' => $revisionId ), array( 'ID' ) );
		foreach ( $rows as $row ) {
			$attachments->update( array( 'post_id' => $sourcePostId ), array( 'ID' => (int) $row['ID'] ) );
		}
	}
}
