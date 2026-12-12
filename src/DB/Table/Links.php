<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * WordPress links 表（友情链接）。
 *
 * 只声明表配置；通用行级 CRUD 沿用 Row 基类。
 */
final class Links extends Row {
	protected string $table      = 'links';
	protected string $object     = 'link';
	protected string $primaryKey = 'link_id';

	/** @var array<int, string> */
	protected array $required = array( 'link_url' );
}
