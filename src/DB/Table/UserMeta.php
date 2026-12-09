<?php
declare( strict_types=1 );

namespace App\DB\Table;

/**
 * WordPress usermeta 表。
 *
 * meta 语义见基类；本类只声明表配置。通用行级 CRUD 沿用 Row 基类，
 * 按对象读写的 getValue / setValue / deleteValue 与 wnd_meta 专用的
 * getWndMeta / setWndMeta / deleteWndMeta 走 Meta 基类。
 */
final class UserMeta extends Meta {
	protected string $table      = 'usermeta';
	protected string $object     = 'user_meta';
	protected string $primaryKey = 'umeta_id';
	protected string $idColumn   = 'user_id';

	/** @var array<int, string> */
	protected array $required = array( 'user_id', 'meta_key' );
}
