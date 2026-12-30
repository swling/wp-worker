<?php
declare( strict_types=1 );

namespace App\DB\Table;

/**
 * WordPress termmeta 表。
 *
 * meta 语义见基类；本类只声明表配置。通用按主键的行级 CRUD 沿用 Row 基类，
 * 按对象读写的 getValue / setValue / deleteValue 走 Meta 基类。
 */
final class TermMeta extends Meta {
	/** termmeta 按对象 ID 的持久缓存组名；get_term_meta() 使用。 */
	public const CACHE_GROUP = 'wkr_term_meta';

	protected string $table      = 'termmeta';
	protected string $object     = 'term_meta';
	protected string $primaryKey = 'meta_id';
	protected string $idColumn   = 'term_id';

	/** @var array<int, string> */
	protected array $required = array( 'term_id', 'meta_key' );
}
