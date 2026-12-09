<?php
declare( strict_types=1 );

use App\Auth\Auth;

/**
 * 权限判断全局函数。
 *
 * 与 WordPress 同形，调用方不必引入 Auth / AuthUser / CapabilityMap：
 * 身份从请求级缓存读取，未登录一律返回安全默认值。
 */

/**
 * 当前请求是否已登录。
 *
 * @return bool 已解析出登录用户返回 true
 */
function is_user_logged_in(): bool {
	return Auth::currentUser() !== null;
}

/**
 * 取当前登录用户 ID。
 *
 * @return int 用户 ID，未登录返回 0
 */
function get_current_user_id(): int {
	$user = Auth::currentUser();
	if ( $user === null ) {
		return 0;
	}

	return $user->id;
}

/**
 * 判断当前用户是否具备某项能力。
 *
 * @param string $capability 能力名，如 manage_options 或 edit_post
 * @param ?int $objectAuthorId 对象作者 ID；不传表示只判基础能力
 * @return bool 未登录或能力不足返回 false
 */
function current_user_can( string $capability, ?int $objectAuthorId = null ): bool {
	$user = Auth::currentUser();
	if ( $user === null ) {
		return false;
	}

	return $user->can( $capability, $objectAuthorId );
}

/**
 * 判断当前用户是否具备指定角色。
 *
 * @param string $role 角色标识，如 administrator / editor / author
 * @return bool 未登录或角色不符返回 false
 */
function has_role( string $role ): bool {
	$user = Auth::currentUser();
	if ( $user === null ) {
		return false;
	}

	return $user->hasRole( $role );
}

/**
 * 判断当前用户是否为管理员（项目最高角色）。
 *
 * @return bool 具备 administrator 角色返回 true
 */
function is_administrator(): bool {
	return has_role( 'administrator' );
}

/**
 * 判断当前用户是否为编辑。
 *
 * @return bool 具备 editor 角色返回 true
 */
function is_editor(): bool {
	return has_role( 'editor' );
}

/**
 * 判断当前用户是否为作者。
 *
 * @return bool 具备 author 角色返回 true
 */
function is_author(): bool {
	return has_role( 'author' );
}
