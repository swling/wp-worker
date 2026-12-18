<?php
declare( strict_types=1 );

namespace App\Permission;

use App\Schema\PostStatuses;
use InvalidArgumentException;
use function apply_filters;
use function current_user_can;
use function get_current_user_id;

/**
 * 文章查询权限：状态范围与作者范围集中在这里裁决。
 *
 * 规则：
 * - 公开查询只能读公开状态，不限作者；
 * - 面板查询持有 edit_posts 时可查自己全部状态，作者限定为当前用户；
 * - 面板查询持有 manage_others 时可查任意作者的任意状态。
 *
 * 本类只读权限与状态声明，不查库；参数名形态转换由 PostsQueryParamsParser
 * 负责，接口层在转换后调用本类收窄范围。状态哨兵 any（全部允许状态）的
 * 语义也在这里裁决，因为它展开成哪些状态取决于上下文与当前用户能力。
 */
final class PostQueryPermission {
	/**
	 * 给转换后的查询参数加上状态与作者范围。
	 *
	 * post_status 为 any 或空时取上下文默认状态集合，其余须在允许范围内。
	 *
	 * @param array<string, mixed> $args    已转换的查询参数
	 * @param string               $context 查询上下文，admin 为管理面板
	 * @return array<string, mixed> 收窄后的查询参数
	 */
	public static function applyQueryScope( array $args, string $context ): array {
		$status = $args['post_status'] ?? '';

		if ( ! is_scalar( $status ) ) {
			throw new InvalidArgumentException( 'status must be a string' );
		}

		$status = (string) $status;

		if ( $status === '' || $status === 'any' ) {
			$args['post_status'] = static::defaultStatuses( $context );
		} elseif ( ! in_array( $status, static::allowedStatuses( $context ), true ) ) {
			throw new InvalidArgumentException( 'status is not allowed' );
		}

		$author = static::authorScope( $context );
		if ( $author !== null ) {
			$args['author'] = $author;
		}

		return $args;
	}

	/**
	 * 单条查询权限：公开状态人人可读，其余按对象级 edit_post 判断作者归属。
	 * 本类只给出裁决结果，越权的状态码由调用侧决定。
	 *
	 * @param array<string, mixed> $post 文章行
	 * @return bool 允许读取返回 true
	 */
	public static function canReadPost( array $post ): bool {
		$status = (string) ( $post['post_status'] ?? '' );

		if ( in_array( $status, static::publicStatuses(), true ) ) {
			return true;
		}

		return current_user_can( 'edit_post', (int) ( $post['post_author'] ?? 0 ) );
	}

	/**
	 * 缺省查询的状态集合：公开查询只取 publish，面板按声明的面板集合取值。
	 *
	 * @param string $context 查询上下文
	 * @return array<int, string>|string 状态列表或单个状态名
	 */
	private static function defaultStatuses( string $context ): array | string {
		if ( static::canScopeOwn( $context ) ) {
			return PostStatuses::getAdminNames();
		}

		return 'publish';
	}

	/**
	 * 允许筛选的状态：面板持有 edit_posts 时取全部已声明状态，其余取公开白名单。
	 *
	 * @param string $context 查询上下文
	 * @return array<int, string> 状态名列表
	 */
	private static function allowedStatuses( string $context ): array {
		if ( static::canScopeOwn( $context ) ) {
			return array_keys( PostStatuses::getAll() );
		}

		return static::publicStatuses();
	}

	/**
	 * 公开查询白名单：状态声明的 public 属性为准，旧过滤器保留兼容。
	 * 前端页面入口与公开 API 共用同一份范围，避免前台仍写死 publish。
	 *
	 * @return array<int, string> 状态名列表
	 */
	public static function publicStatuses(): array {
		$defaults = PostStatuses::getPublicNames();
		$statuses = apply_filters( 'wkr_posts_public_statuses', $defaults );

		if ( ! is_array( $statuses ) ) {
			return $defaults;
		}

		$allowed = array();

		foreach ( $statuses as $status ) {
			if ( is_string( $status ) ) {
				$allowed[] = $status;
			}
		}

		return $allowed;
	}

	/**
	 * 作者范围：持有 edit_posts 但无 manage_others 时限定为当前用户。
	 *
	 * @param string $context 查询上下文
	 * @return ?int 当前用户 ID；不限作者返回 null
	 */
	private static function authorScope( string $context ): ?int {
		if ( ! static::canScopeOwn( $context ) ) {
			return null;
		}
		if ( current_user_can( 'manage_others' ) ) {
			return null;
		}

		return get_current_user_id();
	}

	/**
	 * 面板查询是否允许收窄到当前用户：普通公开查询不走对象范围。
	 *
	 * @param string $context 查询上下文
	 * @return bool 面板上下文且持有 edit_posts 返回 true
	 */
	private static function canScopeOwn( string $context ): bool {
		return $context === 'admin' && current_user_can( 'edit_posts' );
	}
}
