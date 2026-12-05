<?php
declare( strict_types=1 );

namespace App\Api\Query;

use App\Api\QueryApi;
use App\Application;
use App\Health\Probe;
use App\Http\Request;
use App\Http\Response;

/**
 * GET /api/query/health
 *
 * 健康检查：探测数据库与 Redis 状态，不读业务数据，也不走查询缓存。
 * 健康时 200，任一项故障返回 503，探测结果在 data 中。
 */
final class Health extends QueryApi {
	// 不读业务表，绕开查询缓存层：不创建 QueryCache 实例，meta.cache 保持 none。
	protected bool $cacheEnabled = false;

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		return array( 'name' => $request->queryString( 'name', 'anonymous' ) );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query( array $input ): array {
		$health = Probe::check( $this->database );

		return array(
			'pong'     => true,
			'name'     => (string) $input['name'],
			'status'   => $health['status'],
			'requests' => Application::requestCount(),
			'checks'   => array(
				'db'    => $health['db'],
				'redis' => $health['redis'],
			),
		);
	}

	/**
	 * 健康状态用 HTTP 状态码表达，便于监控系统直接判断；响应体仍是统一信封。
	 */
	#[\Override]
	protected function respond( mixed $data ): Response {
		$status = is_array( $data ) && ( $data['status'] ?? '' ) === 'ok' ? 200 : 503;

		return Response::json( $data, $status );
	}
}
