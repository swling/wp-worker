<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Auth\AuthUser;

/**
 * 权限判断全局函数。
 *
 * 与 WordPress 同形，调用方不必引入 Auth / AuthUser / CapabilityMap：
 * 不传 userId 时读当前请求的登录身份，传入 userId 时判断指定用户；
 * 未登录或用户不存在一律返回安全默认值。
 */

/**
 * 取当前登录用户身份，传入 ID 时取指定用户身份。
 *
 * @param ?int $userId 指定用户 ID；null 表示当前登录用户
 * @return ?AuthUser 用户身份，未登录或用户不存在返回 null
 */
function wkr_get_current_user( ?int $userId ): ?AuthUser {
	if ( $userId === null ) {
		return Auth::getCurrentUser();
	}

	return Auth::getUserById( $userId );
}

/**
 * 判断当前请求是否已登录，或指定用户是否存在有效身份。
 *
 * @param ?int $userId 指定用户 ID；不传表示当前登录用户
 * @return bool 存在有效身份返回 true
 */
function is_user_logged_in( ?int $userId = null ): bool {
	return wkr_get_current_user( $userId ) !== null;
}

/**
 * 取当前登录用户 ID。
 *
 * @return int 用户 ID，未登录返回 0
 */
function get_current_user_id(): int {
	$user = Auth::getCurrentUser();
	if ( $user === null ) {
		return 0;
	}

	return $user->id;
}

/**
 * 判断当前用户或指定用户是否具备某项能力。
 *
 * @param string $capability 能力名，如 manage_options 或 edit_post
 * @param ?int $objectAuthorId 对象作者 ID；不传表示只判基础能力
 * @param ?int $userId 指定用户 ID；不传表示当前登录用户
 * @return bool 用户不存在或能力不足返回 false
 */
function current_user_can( string $capability, ?int $objectAuthorId = null, ?int $userId = null ): bool {
	$user = wkr_get_current_user( $userId );
	if ( $user === null ) {
		return false;
	}

	return $user->can( $capability, $objectAuthorId );
}

/**
 * 判断当前用户或指定用户是否具备指定角色。
 *
 * @param string $role 角色标识，如 administrator / editor / author
 * @param ?int $userId 指定用户 ID；不传表示当前登录用户
 * @return bool 用户不存在或角色不符返回 false
 */
function has_role( string $role, ?int $userId = null ): bool {
	$user = wkr_get_current_user( $userId );
	if ( $user === null ) {
		return false;
	}

	return $user->hasRole( $role );
}

/**
 * 判断当前用户或指定用户是否为管理员（项目最高角色）。
 *
 * @param ?int $userId 指定用户 ID；不传表示当前登录用户
 * @return bool 具备 administrator 角色返回 true
 */
function is_administrator( ?int $userId = null ): bool {
	return has_role( 'administrator', $userId );
}

/**
 * 判断当前用户或指定用户是否为编辑。
 *
 * @param ?int $userId 指定用户 ID；不传表示当前登录用户
 * @return bool 具备 editor 角色返回 true
 */
function is_editor( ?int $userId = null ): bool {
	return has_role( 'editor', $userId );
}

/**
 * 判断当前用户或指定用户是否为作者。
 *
 * @param ?int $userId 指定用户 ID；不传表示当前登录用户
 * @return bool 具备 author 角色返回 true
 */
function is_author( ?int $userId = null ): bool {
	return has_role( 'author', $userId );
}

/**
 * 判断当前用户或指定用户是否为管理者（编辑或超级管理员）。
 *
 * 对齐插件 wnd_is_manager：editor 与 administrator 均视为管理者。
 * 业务层判断管理范围统一走本函数，不再各处自行拼角色判断。
 *
 * @param ?int $userId 指定用户 ID；不传表示当前登录用户
 * @return bool 编辑或超级管理员返回 true
 */
function is_manager( ?int $userId = null ): bool {
	return has_role_or_higher( 'editor', $userId );
}

/**
 * 判断当前用户是否达到角色门槛。
 *
 * 门槛由低到高为 user / editor / admin：user 匹配所有登录用户，
 * editor 匹配编辑与管理员，admin 只匹配管理员。author 等同于 user，
 * administrator 等同于 admin。
 *
 * @param string $minimumRole 最低角色门槛
 * @param ?int $userId 指定用户 ID；不传表示当前登录用户
 * @return bool 用户不存在或角色低于门槛返回 false
 */
function has_role_or_higher( string $minimumRole, ?int $userId = null ): bool {
	$user = wkr_get_current_user( $userId );
	if ( $user === null ) {
		return false;
	}

	$levels = array(
		'user'          => 1,
		'author'        => 1,
		'editor'        => 2,
		'admin'         => 3,
		'administrator' => 3,
	);
	$required = $levels[ $minimumRole ] ?? 0;
	if ( $required === 0 ) {
		return false;
	}

	foreach ( $user->roles as $role ) {
		if ( ( $levels[ $role ] ?? 0 ) >= $required ) {
			return true;
		}
	}

	return false;
}
