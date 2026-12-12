<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * wnd-frontend 用户账户表（wnd_users）。
 *
 * 与 wnd-frontend 共用同一张表，存放余额与登录统计；user_id 为唯一键。
 * 类名保留 Wnd 前缀，以区别于 WordPress 原生 users 表。
 */
final class WndUsers extends Row {
	protected string $table      = 'wnd_users';
	protected string $object     = 'wnd_user';
	protected string $primaryKey = 'ID';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( 'user_id' );

	/** @var array<int, string> */
	protected array $required = array( 'user_id' );
}
