<?php
declare( strict_types=1 );

namespace App\Api\Query;

use App\Api\QueryApi;
use App\Application;
use App\Cache\Backend\CacheBackendException;
use App\Cache\Backend\CacheBackendFactory;
use App\Http\Request;
use Throwable;

/**
 * GET /api/query/health
 *
 * 健康检查：探测数据库与 Redis 状态，不读业务数据，也不走查询缓存。
 * 始终返回 200；健康结论在 data.status（ok / degraded），监控方解析响应体判断，不依赖 HTTP 码。
 */
final class Health extends QueryApi {
	// 监控探测需匿名可访问：不读业务表，绕开查询缓存层，不创建 QueryCache 实例，meta.query_cache 保持 none。
	protected bool $allowAnonymous = true;
	protected bool $cacheEnabled = false;

	/**
	 * 解析 name 参数，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$this->queryArgs = array( 'name' => $request->getQueryString( 'name', 'anonymous' ) );
	}

	/**
	 * 探测数据库与缓存状态。
	 * @return array<string, mixed> 健康结论
	 */
	#[\Override]
	protected function query(): array {
		$db    = $this->probeDatabase();
		$redis = $this->probeCache();

		return array(
			'pong'     => true,
			'name'     => (string) $this->queryArgs['name'],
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
