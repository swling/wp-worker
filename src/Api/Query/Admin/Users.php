<?php
declare( strict_types=1 );

namespace App\Api\Query\Admin;

use App\Api\Query\UsersQueryParamsParser;
use App\Api\QueryApi;
use App\Auth\CapabilityMap;
use App\DB\Query\UsersQuery;
use App\DB\Table\WndUsers;
use App\Http\HttpException;
use App\Http\Request;
use InvalidArgumentException;
use function is_administrator;
use function is_user_logged_in;

/**
 * GET /api/query/admin/users
 *
 * 管理端用户列表：对齐插件 Wnd_Users，返回角色、封禁状态与 wnd_users 统计
 * （余额 / 登录次数 / 最近登录 / IP）。query/users 不带这些字段，
 * 管理端单独成节点并要求管理员权限。
 *
 * 排序扩展：post_count / login_count / last_login 走解析器白名单，
 * 排序表达式与 JOIN 由 UsersQuery 按逻辑名处理。
 * 筛选扩展：role 走 {prefix}capabilities 的 LIKE 条款，status 走 status meta。
 */
final class Users extends QueryApi {
	/** 多行列表查询，显式开启查询缓存。 */
	protected bool $cacheEnabled = true;

	/** @var array<int, string> wnd_users 批量读取列 */
	private const STAT_COLUMNS = array( 'user_id', 'balance', 'login_count', 'last_login', 'client_ip' );

	/**
	 * 列表依赖 users / usermeta / wnd_users / posts 四表：前三表影响行与统计，
	 * posts 影响文章数排序结果。
	 *
	 * @return array<int, string>
	 */
	#[\Override]
	protected function cacheTables(): array {
		return array( 'users', 'usermeta', 'wnd_users', 'posts' );
	}

	/**
	 * 鉴权：先拦匿名返 401，再按管理员门槛返 403。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		unset( $request );
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
		if ( ! is_administrator() ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}
	}

	/**
	 * 参数解析：公开参数交给 UsersQueryParamsParser（带管理端排序映射），
	 * 再追加 role / status 两个 meta_query 条款。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，参数非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$query = $request->getQuery();

		try {
			$args = UsersQueryParamsParser::parse( $query );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'invalid_query', $e->getMessage() );
		}

		$role   = $request->getQueryString( 'role' );
		$status = $request->getQueryString( '_meta_status' );

		if ( $role !== null && $role !== '' ) {
			if ( ! CapabilityMap::hasRole( $role ) ) {
				throw HttpException::badRequest( 'invalid_query', 'role is not allowed' );
			}

			// meta_query 的 LIKE 子句自行包裹通配符，这里只给带引号的序列化片段。
			$args['meta_query'][] = array(
				'key'     => $GLOBALS['wpdb']->prefix . 'capabilities',
				'value'   => '"' . $role . '"',
				'compare' => 'LIKE',
			);
		}

		if ( $status !== null && $status !== '' ) {
			$args['meta_query'][] = array( 'key' => 'status', 'value' => $status, 'compare' => '=' );
		}

		$this->queryArgs = array(
			'args'     => $args,
			'page'     => $args['paged'],
			'per_page' => $args['posts_per_page'],
		);
	}

	/**
	 * 拼出查询参数并跑完 pre_query，用最终参数作为缓存键与查询的共同输入。
	 *
	 * @param array<string, mixed> $queryArgs API 校验后的输入
	 * @return array<string, mixed> UsersQuery 的最终参数
	 */
	#[\Override]
	protected function resolveQueryArgs( array $queryArgs ): array {
		$args                   = $queryArgs['args'];
		$args['posts_per_page'] = $queryArgs['per_page'] + 1;
		$args['offset']         = ( $queryArgs['page'] - 1 ) * $queryArgs['per_page'];

		try {
			return ( new UsersQuery() )->resolveArgs( $args );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'invalid_query', $e->getMessage() );
		}
	}

	/**
	 * 执行查询并附加角色、状态与统计。
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query(): array {
		$queryArgs = $this->queryArgs;
		$resolved  = $this->resolvedArgs() ?? $this->resolveQueryArgs( $queryArgs );

		try {
			$query = new UsersQuery();
			$rows  = $query->queryResolved( $resolved );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'invalid_query', $e->getMessage() );
		}

		$hasMore = count( $rows ) > $queryArgs['per_page'];
		if ( $hasMore ) {
			array_pop( $rows );
		}

		$rows = $query->attachMeta( $rows );
		$rows = $this->decorateRows( $rows );

		return array(
			'items'    => $rows,
			'has_more' => $hasMore,
			'page'     => $queryArgs['page'],
			'per_page' => $queryArgs['per_page'],
		);
	}

	/**
	 * 给结果行附加角色、封禁状态与 wnd_users 统计。
	 *
	 * 角色从已预取的 capabilities meta 解析，不逐条查库；统计用一条 IN 查询
	 * 批量取回后按 user_id 对齐，缺失统计的用户给出零值行。
	 *
	 * @param array<int, array<string, mixed>> $rows 已挂 meta 的结果行
	 * @return array<int, array<string, mixed>> 附加后的结果行
	 */
	private function decorateRows( array $rows ): array {
		if ( $rows === array() ) {
			return $rows;
		}

		$ids   = array_map( static fn ( array $row ): int => (int) $row['ID'], $rows );
		$stats = ( new WndUsers() )->queryByFieldIds( 'user_id', $ids, array( 'columns' => static::STAT_COLUMNS ) );

		$byUser = array();
		foreach ( $stats as $stat ) {
			$byUser[ (int) $stat['user_id'] ] = $stat;
		}

		$capKey = $GLOBALS['wpdb']->prefix . 'capabilities';

		foreach ( $rows as &$row ) {
			$row['roles']  = $this->rolesFromMeta( $row['meta'] ?? array(), $capKey );
			$row['status'] = $this->statusFromMeta( $row['meta'] ?? array() );

			$id            = (int) $row['ID'];
			$row['wnd_user'] = $byUser[ $id ] ?? array(
				'balance'     => 0,
				'login_count' => 0,
				'last_login'  => 0,
				'client_ip'   => '',
			);

			unset( $row['meta'] );
		}
		unset( $row );

		return $rows;
	}

	/**
	 * 从 capabilities meta 解析角色名列表。
	 *
	 * @param array<string, mixed> $meta   user meta 映射
	 * @param string               $capKey capabilities 的 meta_key
	 * @return array<int, string> 角色名列表
	 */
	private function rolesFromMeta( array $meta, string $capKey ): array {
		$caps = $meta[ $capKey ][0] ?? null;
		if ( ! is_array( $caps ) ) {
			return array();
		}

		$roles = array();
		foreach ( $caps as $role => $enabled ) {
			if ( is_string( $role ) && $enabled && CapabilityMap::hasRole( $role ) ) {
				$roles[] = $role;
			}
		}

		return $roles;
	}

	/**
	 * 从 status meta 读取封禁状态，未设置视为 ok。
	 *
	 * @param array<string, mixed> $meta user meta 映射
	 * @return string 状态值
	 */
	private function statusFromMeta( array $meta ): string {
		$status = $meta['status'][0] ?? 'ok';

		return is_string( $status ) && $status !== '' ? $status : 'ok';
	}
}
