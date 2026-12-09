<?php
declare( strict_types=1 );

namespace App\Auth;

/**
 * 角色到能力的静态映射。
 *
 * 只覆盖本项目实际用到的能力：读、内容增删改、分类、用户、设置与上传。
 * 对象级能力（edit_post / delete_post / publish_post）先判基础能力，再按作者
 * 归属决定是否需要“管理他人内容”的能力。不读数据库、不缓存请求状态。
 */
final class CapabilityMap {
	/** @var array<string, array<int, string>> 角色 => 直接持有的能力 */
	private const DIRECT_CAPABILITIES = array(
		'administrator' => array(
			'read',
			'edit_posts',
			'edit_others_posts',
			'publish_posts',
			'delete_posts',
			'delete_others_posts',
			'manage_terms',
			'manage_users',
			'manage_options',
			'upload_files',
		),
		'editor'      => array( 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'delete_posts', 'delete_others_posts', 'manage_terms', 'upload_files' ),
		'author'      => array( 'read', 'edit_posts', 'publish_posts', 'delete_posts', 'upload_files' ),
		'contributor' => array( 'read', 'edit_posts', 'delete_posts' ),
		'subscriber'  => array( 'read' ),
	);

	/** @var array<string, string> 对象级能力 => 基础能力 */
	private const OBJECT_BASE = array(
		'edit_post'    => 'edit_posts',
		'delete_post'  => 'delete_posts',
		'publish_post' => 'publish_posts',
	);

	/** @var array<string, string> 对象级能力 => 操作他人内容所需能力 */
	private const OBJECT_OTHERS = array(
		'edit_post'    => 'edit_others_posts',
		'delete_post'  => 'delete_others_posts',
		'publish_post' => 'edit_others_posts',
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
	 * 判断角色是否具备某项能力。
	 *
	 * @param array<int, string> $roles 角色名列表
	 * @param string $capability 能力名，对象级能力为 edit_post / delete_post / publish_post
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
	 * 对象级能力：自己的内容看基础能力，他人的内容还要看对应的 others 能力。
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

		return isset( $capabilities[ static::OBJECT_OTHERS[ $capability ] ] );
	}
}
