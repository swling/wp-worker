<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * 用户身份验证表（wnd_auths）。
 *
 * 与 wnd-frontend 共用同一张表：(type, identifier) 为复合唯一索引，
 * 第三方 openID 绑定写在这里，老站点已有的绑定无需迁移即可用于本服务登录。
 */
final class WndAuths extends Row {
	protected string $table      = 'wnd_auths';
	protected string $object     = 'auth';
	protected string $primaryKey = 'ID';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( array( 'type', 'identifier' ) );

	/** @var array<int, string> */
	protected array $required = array( 'user_id', 'identifier', 'type', 'credential', 'time' );
}
