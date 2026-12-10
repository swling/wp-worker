<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * WordPress users 表。
 *
 * 只声明表配置与按用户标识查询的便捷方法；通用增删改查走 Row 基类。
 */
final class Users extends Row {
	protected string $table      = 'users';
	protected string $object     = 'user';
	protected string $primaryKey = 'ID';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( 'user_login' );

	/** @var array<int, string> */
	protected array $required = array( 'user_login' );

	public function getByLogin( string $login ): ?array {
		return $this->find( array( 'user_login' => $login ) );
	}

	public function getByEmail( string $email ): ?array {
		return $this->find( array( 'user_email' => $email ) );
	}

	/**
	 * 登录名或邮箱：供登录入口按同一个输入查找用户。
	 */
	public function getByLoginOrEmail( string $login ): ?array {
		return $this->find(
			array(
				'OR' => array(
					'user_login' => $login,
					'user_email' => $login,
				),
			)
		);
	}
}
