<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * wnd-frontend 附件记录表（wnd_attachments）。
 *
 * 与 wnd-frontend 共用同一张表，记录已上传文件；post_id / user_id /
 * attachment_id 均为普通索引，无唯一键。required 对齐插件的 required_columns：
 * 只要求文件路径与 MIME 类型，关联 ID 与时间由写入方按需补充。
 */
final class WndAttachments extends Row {
	protected string $table      = 'wnd_attachments';
	protected string $object     = 'attachment';
	protected string $primaryKey = 'ID';

	/** @var array<int, string> */
	protected array $required = array( 'file_path', 'mime_type' );
}
