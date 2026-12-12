<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * wnd-frontend 文章统计表（wnd_analyses）。
 *
 * 与 wnd-frontend 共用同一张表，每篇文章一行统计；post_id 为唯一键。
 * required 对齐插件的 required_columns：post_id 与起始日期 last_viewed_date，
 * 其余统计列带默认值，不要求调用方提供。
 */
final class WndAnalyses extends Row {
	protected string $table      = 'wnd_analyses';
	protected string $object     = 'analysis';
	protected string $primaryKey = 'ID';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( 'post_id' );

	/** @var array<int, string> */
	protected array $required = array( 'post_id', 'last_viewed_date' );
}
