<?php
declare( strict_types=1 );

namespace App\Api;

use App\Cache\QueryCache;
use App\Http\HttpException;
use App\Http\Request;

/**
 * 查询类 API 基类：只读，GET。
 *
 * 与 wnd-frontend 的 query / posts / users API 对应，
 * 统一返回 JSON 中的 data 字段。
 */
abstract class QueryApi extends BaseApi {
	/** @var array<int, string> */
	protected array $methods = array( 'GET' );

	// 默认要求登录：匿名一律 401，只有明确公开的查询接口才覆盖为 true。
	protected bool $allowAnonymous = false;

	// 默认关闭：查询缓存按表代际失效，只给多行列表接口开启；单条身份等值读走行级精确持久缓存。
	protected bool $cacheEnabled = false;

	/** 查询类按需创建的缓存实例，非查询接口不持有。 */
	private ?QueryCache $queryCache = null;

	/**
	 * 本次请求解析后的查询参数，由 parseData() 写入，query() 只读本属性。
	 * 取长补短：保留本项目实例形态与缓存层，只把原先的数组传参改为属性承载。
	 * @var array<string, mixed>
	 */
	protected array $queryArgs = array();

	/**
	 * 本次请求跑完 pre_query 的最终查询参数，由 resolveQueryArgs() 写入。
	 *
	 * 存字段而非透传参数，是为了不改 query() 的抽象签名——主题等外部子类
	 * 仍按单参数实现。只有覆盖 resolveQueryArgs() 的列表接口需要读它。
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $resolvedArgs = null;

	/**
	 * 查询类默认鉴权：匿名返回 401，公开接口覆盖 $allowAnonymous 放行。
	 * @param Request $request 当前请求
	 * @return void 无返回值，未登录抛 401
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		unset( $request );
		if ( ! $this->allowAnonymous && $this->currentUser === null ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
	}

	/**
	 * 编排解析与查询：parseData() 写 $this->queryArgs，query() 无参读属性。
	 * 走缓存时先把参数交给 resolveQueryArgs() 跑完 pre_query，用最终参数算键；
	 * loader 拿到同一份最终参数执行，钩子改写（含读取请求状态的改写）因此进键。
	 *
	 * @param Request $request 当前请求
	 * @return mixed 查询结果
	 */
	#[\Override]
	final protected function process( Request $request ): mixed {
		$this->parseData( $request );

		if ( ! $this->cacheEnabled ) {
			return $this->query();
		}

		$this->resolvedArgs = $this->resolveQueryArgs( $this->queryArgs );

		return $this->queryCache()->getOrLoad(
			$this->cacheTables(),
			static::class,
			$this->resolvedArgs,
			$this->cacheTtl(),
			fn (): array => $this->query()
		);
	}

	/**
	 * 解析请求参数写入 $this->queryArgs，只校验赋值不查库。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	abstract protected function parseData( Request $request ): void;

	/**
	 * 执行查询，读 $this->queryArgs / resolvedArgs()，不接收传参。
	 * @return array<string, mixed> 查询结果
	 */
	abstract protected function query(): array;

	/**
	 * 本次请求跑完 pre_query 的最终参数；未覆盖 resolveQueryArgs() 时返回 null。
	 *
	 * @return array<string, mixed>|null
	 */
	final protected function resolvedArgs(): ?array {
		return $this->resolvedArgs;
	}

	/**
	 * 把 API 输入解析为查询类的最终参数，供缓存键与查询共用。
	 *
	 * 默认原样返回：单条查询不跑 pre_query、不缓存。列表接口覆盖本方法，
	 * 拼出查询参数后调用查询类的 resolveArgs()，让钩子改写进入缓存键。
	 * 返回值由 process() 存入 resolvedArgs()，query() 执行时取用，与缓存键同源。
	 *
	 * @param array<string, mixed> $queryArgs API 校验后的输入
	 * @return array<string, mixed> 查询类的最终参数
	 */
	protected function resolveQueryArgs( array $queryArgs ): array {
		return $queryArgs;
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
	 * 默认返回空数组表示不走查询缓存：该层按表代际失效、命中需两次 Redis 往返，
	 * 适合列表等较重查询；单条身份等值读由 Table 子类的行级精确持久缓存承担。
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
}
