<?php
declare( strict_types=1 );

namespace App\Api\Query;

use App\Api\QueryApi;
use App\Application;
use App\Cache\CacheBackendException;
use App\Cache\CacheBackendFactory;
use App\Http\Request;
use Throwable;

/**
 * GET /api/query/health
 *
 * 健康检查：探测数据库与 Redis 状态，不读业务数据，也不走查询缓存。
 * 始终返回 200；健康结论在 data.status（ok / degraded），监控方解析响应体判断，不依赖 HTTP 码。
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
	 * @param array<string, mixed> $queryArgs
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query( array $queryArgs ): array {
		$db    = $this->probeDatabase();
		$redis = $this->probeCache();

		return array(
			'pong'     => true,
			'name'     => (string) $queryArgs['name'],
			'status'   => $db === 'ok' && $redis !== 'error' ? 'ok' : 'degraded',
			'requests' => Application::requestCount(),
			'checks'   => array(
				'db'    => $db,
				'redis' => $redis,
			),
		);
	}

	/**
	 * 用最轻量的 SELECT 1 验证连接可用；失败作为状态数据返回，不抛异常。
	 * @return string 数据库状态：ok 或 error
	 */
	private function probeDatabase(): string {
		try {
			$this->database->connection()->query( 'SELECT 1' );
			return 'ok';
		} catch ( Throwable ) {
			return 'error';
		}
	}

	/**
	 * 后端未启用时按 disabled 处理；探测失败记为 error。
	 * @return string 缓存后端状态：ok / disabled / error
	 */
	private function probeCache(): string {
		$backend = CacheBackendFactory::current();

		if ( $backend === null ) {
			return 'disabled';
		}

		try {
			return $backend->ping() ? 'ok' : 'error';
		} catch ( CacheBackendException ) {
			return 'error';
		}
	}
}
