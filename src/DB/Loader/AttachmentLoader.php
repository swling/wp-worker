<?php
declare( strict_types=1 );

namespace App\DB\Loader;

use App\DB\Table\WndAttachments;

/**
 * 附件表批量预取与单条读取。
 *
 * 统一复用 WndAttachments 的行级精确缓存：prime() 一条 IN 查询把整批行按身份
 * 填进 RowObjectCache，getAttachment() 按主键读命中同一组键；写库后由 Row 按
 * 身份精确删除，同一请求内写后读也不会残留旧行。
 */
final class AttachmentLoader {
	private readonly WndAttachments $attachments;

	public function __construct() {
		$this->attachments = new WndAttachments();
	}

	/**
	 * 按附件 ID 列表批量预取；调用方负责按缓存开关决定是否调用。
	 *
	 * @param array<int, int> $ids 附件 ID 列表。
	 * @return void 无返回值。
	 */
	public function prime( array $ids ): void {
		$this->attachments->primeRowsByIds( 'ID', $ids );
	}

	/**
	 * 读取单个附件行；未预取时单查一次并回填行级缓存。
	 *
	 * @param int $id 附件 ID。
	 * @return ?array<string, mixed> 命中的行；未命中返回 null。
	 */
	public function getAttachment( int $id ): ?array {
		return $this->attachments->get( $id );
	}
}
