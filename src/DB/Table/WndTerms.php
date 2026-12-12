<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * wnd-frontend 标签归属表（wnd_terms）。
 *
 * 与 wnd-frontend 共用同一张表，记录分类下的标签；(cat_id, tag_id) 为复合唯一键。
 * 类名保留 Wnd 前缀，以区别于 WordPress 原生 terms 表。
 */
final class WndTerms extends Row {
	protected string $table      = 'wnd_terms';
	protected string $object     = 'wnd_term';
	protected string $primaryKey = 'ID';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( array( 'cat_id', 'tag_id' ) );

	/** @var array<int, string> */
	protected array $required = array( 'cat_id', 'tag_id', 'tag_taxonomy' );
}
