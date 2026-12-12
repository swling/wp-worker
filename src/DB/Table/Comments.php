<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * WordPress comments 表。
 *
 * 只声明表配置；评论列表的条件与分页由调用方传入，不在这里拼业务条件。
 */
final class Comments extends Row {
	protected string $table      = 'comments';
	protected string $object     = 'comment';
	protected string $primaryKey = 'comment_ID';

	/** @var array<int, string> */
	protected array $required = array( 'comment_post_ID', 'comment_content' );
}
