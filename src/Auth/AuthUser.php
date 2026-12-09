<?php
declare( strict_types=1 );

namespace App\Auth;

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

	/**
	 * 判断当前用户是否具备某项能力；对象级能力按作者归属判断。
	 *
	 * @param string $capability 能力名，如 edit_posts 或 edit_post
	 * @param ?int $objectAuthorId 对象作者 ID；不传表示只判基础能力
	 * @return bool 是否具备该能力
	 */
	public function can( string $capability, ?int $objectAuthorId = null ): bool {
		return CapabilityMap::can( $this->roles, $capability, $objectAuthorId, $this->id );
	}
}
