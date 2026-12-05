<?php
declare( strict_types=1 );

namespace App\WP;

/**
 * 当前登录用户身份。
 *
 * 只保留权限判断需要的最小信息：用户 ID 与角色列表。
 * 角色的具体 capabilities 映射在需要时再加，不在本对象里隐式查库。
 */
final class AuthUser {
	public readonly int $id;

	/** @var array<int, string> */
	public readonly array $roles;

	/**
	 * @param int $id 用户 ID
	 * @param array<int, string> $roles 角色名列表，如 administrator / author
	 */
	public function __construct( int $id, array $roles ) {
		$this->id    = $id;
		$this->roles = $roles;
	}

	/**
	 * @param string $role 角色标识
	 * @return bool 是否具备指定角色
	 */
	public function hasRole( string $role ): bool {
		return in_array( $role, $this->roles, true );
	}
}
