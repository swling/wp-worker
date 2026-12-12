<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * wnd-frontend 站内信表（wnd_mails）。
 *
 * 与 wnd-frontend 共用同一张表；receiver 是普通索引，可对应多封邮件，
 * 不作为单行缓存身份。required 对齐插件的 required_columns：收件人、
 * 主题、正文与发送时间，发件人由调用上下文填充，status 与 read_at 带默认值，
 * 均不要求调用方提供。
 */
final class WndMails extends Row {
	protected string $table      = 'wnd_mails';
	protected string $object     = 'mail';
	protected string $primaryKey = 'ID';

	/** @var array<int, string> */
	protected array $required = array( 'receiver', 'subject', 'content', 'sent_at' );
}
