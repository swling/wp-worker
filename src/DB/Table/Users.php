<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;
use InvalidArgumentException;

/**
 * WordPress users 表。
 *
 * user_login 与 user_email 业务唯一，getByLogin / getByEmail 按单字段查，
 * 两者都纳入请求内行级缓存的唯一键声明；通用增删改查走 Row 基类。
 * 封禁状态以 user_status 整数列为准，对外用 banned / active 字符串。
 */
final class Users extends Row {
	/** 正常状态，对应对外 active */
	public const STATUS_ACTIVE = 0;

	/** 封禁状态，对应对外 banned */
	public const STATUS_BANNED = 1;

	protected string $table        = 'users';
	protected string $object       = 'user';
	protected string $primaryKey   = 'ID';
	protected string $statusColumn = 'user_status';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( 'user_login', 'user_email' );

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

	/**
	 * 对外状态名转主表状态码，供封禁写入与列表筛选共用。
	 * @param string $name 对外状态名，banned 或 active
	 * @return int 主表状态码
	 */
	public static function statusCodeFromName( string $name ): int {
		if ( $name === 'banned' ) {
			return static::STATUS_BANNED;
		}
		if ( $name === 'active' ) {
			return static::STATUS_ACTIVE;
		}

		throw new InvalidArgumentException( "Unknown user status: {$name}" );
	}

	/**
	 * 主表状态码转对外状态名，未知值按正常态处理。
	 * @param int $code 主表状态码
	 * @return string 对外状态名
	 */
	public static function statusNameFromCode( int $code ): string {
		return $code === static::STATUS_BANNED ? 'banned' : 'active';
	}
}
