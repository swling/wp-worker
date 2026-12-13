<?php
declare( strict_types=1 );

namespace App\Api;

use App\Cache\QueryCache;

/**
 * 查询类 API 基类：只读，GET。
 *
 * 与 wnd-frontend 的 query / posts / users API 对应，
 * 统一返回 JSON 中的 data 字段。
 */
abstract class QueryApi extends BaseApi {
	/** @var array<int, string> */
	protected array $methods = array( 'GET' );

	// 不读业务表的只读探测类（如健康检查）覆盖为 false，完全绕开缓存层。
	protected bool $cacheEnabled = true;

	/** 查询类按需创建的缓存实例，非查询接口不持有。 */
	private ?QueryCache $queryCache = null;

	/**
	 * 查询类只做读取，execute() 在缓存层包装后转交 query()。
	 *
	 * @param array<string, mixed> $queryArgs
	 * @return array<string, mixed>
	 */
	#[\Override]
	final protected function execute( array $queryArgs ): array {
		if ( ! $this->cacheEnabled ) {
			return $this->query( $queryArgs );
		}

		return $this->queryCache()->getOrLoad(
			$this->cacheTables(),
			static::class,
			$queryArgs,
			$this->cacheTtl(),
			fn (): array => $this->query( $queryArgs )
		);
	}

	/**
	 * 按需创建查询缓存实例：只有真正执行查询时才需要，不在 Application 装配期创建。
	 */
	private function queryCache(): QueryCache {
		return $this->queryCache ??= new QueryCache();
	}

	/**
	 * 需要缓存的查询类返回本接口依赖的表名（不含 wp_ 前缀）。
	 *
	 * 默认返回空数组表示不缓存：主键单条查询直接查库比走 Redis 更快，
	 * 因此单条查询类无需覆盖本方法；列表等较重的查询才覆盖并声明依赖表。
	 *
	 * @return array<int, string>
	 */
	protected function cacheTables(): array {
		return array();
	}

	/**
	 * 本接口缓存的生存时间（秒）；null 表示使用 config.php 中的全局值。
	 * 返回 0 或负数时该接口完全不走缓存（不读不写，直接查库）。
	 *
	 * 正值只在写入时使用，不参与缓存键计算：调整 TTL 后旧缓存按原值自然过期，
	 * 新写入用新值，不会让该类缓存整体失效。
	 *
	 * @return ?int
	 */
	protected function cacheTtl(): ?int {
		return null;
	}

	/**
	 * 子类实现具体查询；查不到资源时抛 HttpException。
	 *
	 * @param array<string, mixed> $queryArgs
	 * @return array<string, mixed>
	 */
	abstract protected function query( array $queryArgs ): array;
}
