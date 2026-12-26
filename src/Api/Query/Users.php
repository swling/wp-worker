<?php
declare( strict_types=1 );

namespace App\Api\Query;

use App\Api\QueryApi;
use App\Http\HttpException;
use App\Http\Request;
use App\DB\Query\UsersQuery;
use App\Api\Query\UsersQueryParamsParser;
use InvalidArgumentException;

use function is_administrator;
use function is_user_logged_in;

/**
 * GET /api/query/users
 *
 * 用户列表：查询串经 UsersQueryParamsParser 转成 WP_User_Query 风格参数，交给 UsersQuery 执行。
 * items 每行附带 meta；对外仍返回 has_more / page / per_page，多取一条判断 has_more。
 * 输出列在查询层收窄到白名单，不含 user_pass 等敏感字段；列表含邮箱等资料，仅管理员可读。
 */
final class Users extends QueryApi {
	/** 多行列表查询，显式开启查询缓存。 */
	protected bool $cacheEnabled = true;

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
	 * 列表查询依赖 users 与 usermeta 表，任一表代际变化即失效缓存。
	 *
	 * 本接口的 query() 会 attach usermeta 进结果行，缓存条目含 meta 快照，所以即便
	 * 本次没用 meta_query、关了预热，usermeta 写入也会让缓存快照过期。因此不能按
	 * 本次参数收窄，必须恒声明两张表。
	 *
	 * @return array<int, string>
	 */
	#[\Override]
	protected function cacheTables(): array {
		return array( 'users', 'usermeta' );
	}

	/**
	 * 参数转换与校验由 UsersQueryParamsParser 完成，这里只把非法形态转成 400。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，参数非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		try {
			$args = UsersQueryParamsParser::parse( $request->getQuery() );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'invalid_query', $e->getMessage() );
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
	 * 显式给 offset，避免多取一条后按放大过的 per_page 计算翻页偏移。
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
	 * 用 resolveQueryArgs() 给出的最终参数执行一次 UsersQuery。
	 *
	 * @param array<string, mixed> $queryArgs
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
		$rows = static::filterPublicMeta( $rows );

		return array(
			'items'    => $rows,
			'has_more' => $hasMore,
			'page'     => $queryArgs['page'],
			'per_page' => $queryArgs['per_page'],
		);
	}

	/**
	 * 按 wkr_users_public_meta 收窄结果行的 meta，只对外公开白名单内的键。
	 *
	 * 底层 loader 返回全量 meta，本方法在 attach 之后调用。filter 在一次调用里
	 * 只取一份白名单，不逐行触发。
	 *
	 * @param array<int, array<string, mixed>> $rows 已挂 meta 的结果行
	 * @return array<int, array<string, mixed>> meta 已收窄的结果行
	 */
	private static function filterPublicMeta( array $rows ): array {
		$keys  = apply_filters( 'wkr_users_public_meta', array() );
		$allow = array();
		if ( is_array( $keys ) ) {
			foreach ( $keys as $key ) {
				if ( is_string( $key ) && $key !== '' ) {
					$allow[ $key ] = true;
				}
			}
		}

		foreach ( $rows as &$row ) {
			$row['meta'] = array_intersect_key( $row['meta'] ?? array(), $allow );
		}
		unset( $row );

		return $rows;
	}
}
