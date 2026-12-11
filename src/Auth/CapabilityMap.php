<?php
declare( strict_types=1 );

namespace App\Auth;

/**
 * 角色到能力的静态映射。
 *
 * 框架只保留三个粗粒度角色和面板必需的基础能力：超管、编辑、普通作者。
 * 细粒度权限按具体业务判断，不在这里枚举 WordPress 的全套 capability。
 * 对象级能力按作者归属判断：作者只能操作自己的内容，编辑与超管可操作全部。
 * publish_posts 决定能否把内容置为发布态：仅编辑与超管持有，普通作者只能提交待审。
 * 查询范围同样由能力表达：edit_posts 可查自己全部状态，manage_others 可查他人
 * 全部状态，未持有 edit_posts 的登录用户和匿名请求只能查公开状态。
 */
final class CapabilityMap {
	/** @var array<string, array<int, string>> 角色 => 直接持有的能力 */
	private const DIRECT_CAPABILITIES = array(
		'administrator' => array( 'read', 'edit_posts', 'delete_posts', 'manage_others', 'manage_options', 'publish_posts' ),
		'editor'        => array( 'read', 'edit_posts', 'delete_posts', 'manage_others', 'publish_posts' ),
		'author'        => array( 'read', 'edit_posts', 'delete_posts' ),
	);

	/** @var array<string, string> 对象级能力 => 基础能力 */
	private const OBJECT_BASE = array(
		'edit_post'   => 'edit_posts',
		'delete_post' => 'delete_posts',
	);

	/**
	 * 汇总一组角色持有的全部直接能力。
	 *
	 * @param array<int, string> $roles 角色名列表
	 * @return array<string, bool> 能力名到 true 的映射
	 */
	public static function forRoles( array $roles ): array {
		$capabilities = array();

		foreach ( $roles as $role ) {
			if ( ! isset( static::DIRECT_CAPABILITIES[ $role ] ) ) {
				continue;
			}

			foreach ( static::DIRECT_CAPABILITIES[ $role ] as $capability ) {
				$capabilities[ $capability ] = true;
			}
		}

		return $capabilities;
	}

	/**
	 * 判断角色名是否在框架声明的三角色内。
	 *
	 * @param string $role 角色名
	 * @return bool 已声明返回 true
	 */
	public static function hasRole( string $role ): bool {
		return isset( static::DIRECT_CAPABILITIES[ $role ] );
	}

	/**
	 * 判断角色是否具备某项能力。
	 *
	 * @param array<int, string> $roles 角色名列表
	 * @param string $capability 能力名，对象级能力为 edit_post / delete_post
	 * @param ?int $objectAuthorId 对象作者 ID；不传表示只判基础能力
	 * @param int $userId 当前用户 ID，用于判断对象是否属于自己
	 * @return bool 是否具备该能力
	 */
	public static function can( array $roles, string $capability, ?int $objectAuthorId = null, int $userId = 0 ): bool {
		$capabilities = static::forRoles( $roles );

		if ( isset( static::OBJECT_BASE[ $capability ] ) ) {
			return static::canObject( $capabilities, $capability, $objectAuthorId, $userId );
		}

		return isset( $capabilities[ $capability ] );
	}

	/**
	 * 对象级能力：自己的内容看基础能力，他人的内容看是否具备管理权。
	 *
	 * @param array<string, bool> $capabilities 当前角色的能力集合
	 * @param string $capability 对象级能力名
	 * @param ?int $objectAuthorId 对象作者 ID
	 * @param int $userId 当前用户 ID
	 * @return bool 是否可对该对象执行操作
	 */
	private static function canObject( array $capabilities, string $capability, ?int $objectAuthorId, int $userId ): bool {
		$base = static::OBJECT_BASE[ $capability ];

		if ( ! isset( $capabilities[ $base ] ) ) {
			return false;
		}
		if ( $objectAuthorId === null ) {
			return true;
		}
		if ( $objectAuthorId === $userId ) {
			return true;
		}

		return isset( $capabilities['manage_others'] );
	}
}
