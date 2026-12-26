<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Loader\AttachmentLoader;
use App\DB\Table\WndAttachments;
use InvalidArgumentException;
use RuntimeException;

use function apply_filters;
use function wkr_delete_post_meta;
use function wkr_delete_user_meta;
use function wkr_get_post_meta;
use function wkr_get_user_meta;
use function wkr_update_post_meta;
use function wkr_update_user_meta;

/**
 * 附件领域门面：与存储后端无关，只认附件 ID 与相对文件路径。
 *
 * 对齐 wnd-frontend 的分工：附件表只存相对路径，归属由 post / user 的 wnd_meta
 * 子键记录；URL 如何生成、文件如何删除这两条扩展点交给 wkr_attachment_url 过滤器与
 * Row 自带的 wkr_before_attachment_delete 钩子，由具体存储驱动实现。上传签名是 OSS
 * 特有动作，由上传动作直接调用存储驱动，不经门面。业务层只调用本门面，不感知 OSS。
 */
final class AttachmentService {
	/**
	 * 创建一件上传完成的附件：写附件记录并按归属写 meta，替换同键旧附件。
	 *
	 * @param string $filePath   相对上传目录的文件路径
	 * @param string $mimeType   文件 MIME 类型
	 * @param string $metaKey    归属 meta 键名，可留空（归属文章的正文图片不写 meta）
	 * @param int    $postParent 归属文章 ID，0 表示归属用户
	 * @param int    $userId     归属用户 ID
	 * @return int 新附件记录 ID
	 */
	public function createAttachment( string $filePath, string $mimeType, string $metaKey, int $postParent, int $userId ): int {
		$this->validateOwnership( $postParent, $userId, $metaKey );

		$attachmentId = ( new WndAttachments() )->insert( array(
			'post_id'    => $postParent,
			'user_id'    => $userId,
			'file_path'  => $filePath,
			'mime_type'  => $mimeType,
			'meta_key'   => $metaKey,
			'created_at' => time(),
		) );

		if ( $attachmentId <= 0 ) {
			throw new RuntimeException( 'Failed to create attachment record' );
		}

		$this->attachToOwner( $postParent, $userId, $metaKey, $attachmentId );

		return $attachmentId;
	}

	/**
	 * 由附件 ID 取可访问 URL：先把相对路径拼成默认 URL，再交给 URL 钩子改写。
	 *
	 * 默认 URL 供本地存储直用（相对路径），OSS 驱动会在钩子里换成节点地址或私有签名链接。
	 * 取行走 AttachmentLoader，与列表预热和全局 wkr_get_attachment_url() 共用同一份请求内缓存。
	 *
	 * @param int $attachmentId 附件记录 ID
	 * @return string 附件 URL，记录不存在返回空串
	 */
	public function getAttachmentUrl( int $attachmentId ): string {
		if ( $attachmentId <= 0 ) {
			return '';
		}

		$attachment = ( new AttachmentLoader() )->getAttachment( $attachmentId );

		return $attachment === null ? '' : static::buildAttachmentUrl( $attachment );
	}

	/**
	 * 由已取到的附件记录拼可访问 URL：列表接口逐行调用，不回查附件表。
	 * 纯函数，不读实例状态，故为静态方法，调用方无需为拼一条 URL 创建实例。
	 *
	 * @param array<string, mixed> $attachment 附件记录
	 * @return string 可访问 URL，记录无文件路径时返回空串
	 */
	public static function buildAttachmentUrl( array $attachment ): string {
		$filePath = (string) ( $attachment['file_path'] ?? '' );
		if ( $filePath === '' ) {
			return '';
		}

		$url = '/' . ltrim( $filePath, '/' );

		return (string) apply_filters( 'wkr_attachment_url', $url, $attachment );
	}

	/**
	 * 删除附件：删记录并清归属 meta，物理文件由 Row 的删除钩子通知驱动处理。
	 *
	 * 记录删除是驱动无关的固定动作；Row::delete 发出 wkr_before_attachment_delete，
	 * 驱动从 where 的 ID 查回完整行删远端文件，没有挂载驱动时记录仍会被清掉，
	 * 不会留下孤立记录。归属 meta 的清理对齐插件 wnd_delete_file 回调：
	 * meta_key 为空（正文内图片）时不写 meta，无需清理。
	 *
	 * @param int $attachmentId 附件记录 ID
	 * @return void
	 */
	public function deleteAttachment( int $attachmentId ): void {
		if ( $attachmentId <= 0 ) {
			return;
		}

		$attachment = $this->deleteRecord( $attachmentId );
		if ( $attachment !== null ) {
			$this->detachFromOwner( $attachment );
		}
	}

	/**
	 * 删除附件记录并返回被删记录，供调用方决定是否清理归属 meta。
	 *
	 * 物理文件由 Row::delete 发出的 wkr_before_attachment_delete 通知驱动处理。
	 * 替换同键附件时只调本方法、不清理归属 meta，由调用方直接覆盖写新 ID，
	 * 避免多一轮先清后写的往返。记录不存在时返回 null，不触发任何删除。
	 *
	 * @param int $attachmentId 附件记录 ID
	 * @return array<string, mixed>|null 被删附件记录；ID 无效或记录不存在为 null
	 */
	private function deleteRecord( int $attachmentId ): ?array {
		if ( $attachmentId <= 0 ) {
			return null;
		}

		$attachments = new WndAttachments();
		$attachment  = $attachments->get( $attachmentId );
		if ( $attachment === null ) {
			return null;
		}

		$attachments->delete( array( 'ID' => $attachmentId ) );

		return $attachment;
	}

	/**
	 * 清理指向被删附件的归属 wnd_meta 子键，避免残留指向已不存在的附件。
	 *
	 * 与 attachToOwner 对称：post_parent 大于零删 post meta，否则删 user meta。
	 *
	 * @param array<string, mixed> $attachment 已删除的附件记录
	 * @return void
	 */
	private function detachFromOwner( array $attachment ): void {
		$metaKey = (string) ( $attachment['meta_key'] ?? '' );
		if ( $metaKey === '' ) {
			return;
		}

		$postParent = (int) ( $attachment['post_id'] ?? 0 );
		$ownerId    = $postParent > 0 ? $postParent : (int) ( $attachment['user_id'] ?? 0 );
		if ( $ownerId <= 0 ) {
			return;
		}

		if ( $postParent > 0 ) {
			wkr_delete_post_meta( $ownerId, $metaKey );
		} else {
			wkr_delete_user_meta( $ownerId, $metaKey );
		}
	}

	/**
	 * 生成一条相对文件路径：只按日期分目录，文件名带用户标识防碰撞。
	 * 纯函数，不读实例状态，故为静态方法。
	 *
	 * @param string $extension 小写扩展名
	 * @param int    $userId    归属用户 ID
	 * @return string 相对上传目录的文件路径
	 */
	public static function generateFilePath( string $extension, int $userId ): string {
		return gmdate( 'Y/m/d/' ) . uniqid( 'wkr-' ) . '_' . $userId . '.' . $extension;
	}

	/**
	 * 校验附件归属，避免孤立附件：必须有归属对象，且归属用户时必须有 meta key。
	 *
	 * 对齐插件 Wnd_Upload_File::check() 的两条约束：
	 * 1. post_parent 与 user_id 不可同时为空（必须有归属对象）；
	 * 2. post_parent 与 meta_key 不可同时为空（归属用户时无 meta key 即为孤立）。
	 * 因此归属文章（post_parent>0）时 meta_key 可为空——正文内图片不写 meta；
	 * 归属用户时则必须给出 meta_key（如头像 avatar）。临时节点签名不写附件记录，不受此约束。
	 *
	 * @param int    $postParent 归属文章 ID
	 * @param int    $userId     归属用户 ID
	 * @param string $metaKey    归属 meta 键名
	 * @return void
	 * @throws InvalidArgumentException 无归属对象，或归属用户且无 meta key 时中断
	 */
	private function validateOwnership( int $postParent, int $userId, string $metaKey ): void {
		if ( $postParent <= 0 && $userId <= 0 ) {
			throw new InvalidArgumentException( 'post_id and user_id cannot both be empty' );
		}
		if ( $postParent <= 0 && $metaKey === '' ) {
			throw new InvalidArgumentException( 'post_parent and meta_key cannot both be empty' );
		}
	}

	/**
	 * 把附件 ID 写入归属对象（文章或用户）的 wnd_meta，并清掉同键旧附件。
	 *
	 * post_parent 大于零时归属文章写 post meta，否则归属用户写 user meta（头像等资料场景）。
	 * 归属关系不需要按 meta_key 单独查询，与插件 wnd_get_post_meta 同口径存进 wnd_meta 子键；
	 * 替换前只删旧记录清理物理文件，同键 ID 由随后的覆盖写直接更新，不再先清 meta。
	 *
	 * @param int    $postParent   归属文章 ID，0 表示归属用户
	 * @param int    $userId       归属用户 ID
	 * @param string $metaKey      wnd_meta 数组内的子键名
	 * @param int    $attachmentId 新附件 ID
	 * @return void
	 */
	private function attachToOwner( int $postParent, int $userId, string $metaKey, int $attachmentId ): void {
		if ( $metaKey === '' ) {
			return;
		}

		$ownerId = $postParent > 0 ? $postParent : $userId;
		if ( $postParent > 0 ) {
			$oldId = (int) wkr_get_post_meta( $ownerId, $metaKey );
		} else {
			$oldId = (int) wkr_get_user_meta( $ownerId, $metaKey );
		}

		if ( $oldId > 0 && $oldId !== $attachmentId ) {
			$this->deleteRecord( $oldId );
		}

		if ( $postParent > 0 ) {
			wkr_update_post_meta( $ownerId, $metaKey, $attachmentId );
		} else {
			wkr_update_user_meta( $ownerId, $metaKey, $attachmentId );
		}
	}
}
