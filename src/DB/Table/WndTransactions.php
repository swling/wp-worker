<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * wnd-frontend 交易记录表（wnd_transactions）。
 *
 * 与 wnd-frontend 共用同一张表，记录资金流水；slug 为唯一键，props 存 JSON 原文。
 * uniqueKeys 只声明真正能定位单行的 slug；object_uts 是普通复合索引，
 * 可对应多条交易，不作为单行缓存身份。
 */
final class WndTransactions extends Row {
	protected string $table      = 'wnd_transactions';
	protected string $object     = 'transaction';
	protected string $primaryKey = 'ID';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( 'slug' );

	/** @var array<int, string> */
	protected array $required = array( 'user_id', 'type', 'total_amount', 'payment_gateway', 'status', 'subject', 'slug' );
}
