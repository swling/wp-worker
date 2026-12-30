<?php
declare( strict_types=1 );

namespace App\DB\Table;

/**
 * WordPress commentmeta 表。
 *
 * meta 语义见基类；本类只声明表配置。通用按主键的行级 CRUD 沿用 Row 基类，
 * 按对象读写的 getValue / setValue / deleteValue 走 Meta 基类。
 */
final class CommentMeta extends Meta {
	/** commentmeta 按对象 ID 的持久缓存组名；get_comment_meta() 使用。 */
	public const CACHE_GROUP = 'wkr_comment_meta';

	protected string $table      = 'commentmeta';
	protected string $object     = 'comment_meta';
	protected string $primaryKey = 'meta_id';
	protected string $idColumn   = 'comment_id';

	/** @var array<int, string> */
	protected array $required = array( 'comment_id', 'meta_key' );
}
