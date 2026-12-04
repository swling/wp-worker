<?php
declare( strict_types=1 );

namespace App;

use App\Cache\ObjectCache;
use App\Cache\QueryCache;
use App\Cache\RedisConnection;
use App\Http\Request;
use App\Http\Response;
use RuntimeException;
use Throwable;

/**
 * 应用装配与请求入口。
 *
 * 启动时读取配置并组装 Config / Database / Router；请求处理只创建 Request，
 * 不把请求级状态保存在实例属性上，兼容 FrankenPHP worker 的常驻内存模式。
 */
final class Application {
	private readonly Config   $config;
	private readonly Database $database;
	private readonly Router   $router;

	private function __construct( Config $config ) {
		$this->config   = $config;
		$this->database = new Database( $config );

		// 两套缓存共用同一条 Redis 连接，启动时注入同一份配置。
		RedisConnection::configure( $config );

		$this->router = new Router( $this->database );
	}

	/**
	 * 启动期工厂：检查并读取 config.php，构造不可变配置与应用实例。
	 *
	 * @throws RuntimeException 配置文件缺失时中断启动。
	 */
	public static function create(): static {
		// 配置缺失或结构异常时尽早失败，避免 worker 进入请求循环后反复报错。
		return new static( Config::fromFile() );
	}

	/**
	 * 单个请求入口：构造请求、分发路由、统一兜底异常并输出响应。
	 */
	public function handle(): void {
		$startedAt = hrtime( true );
		$this->database->resetLog();
		QueryCache::resetStats();
		ObjectCache::resetRuntime();

		// 旧代码习惯直接引用全局 $wpdb；实例在 worker 内复用，状态已按请求重置。
		$GLOBALS['wpdb'] = $this->database->wpdb();

		$request = Request::fromGlobals();

		try {
			$response = $this->router->dispatch( $request );
		} catch ( Throwable $e ) {
			// Router 已转换 HttpException；这里只兜底未预期异常，debug 模式才暴露具体消息。
			$response = Response::error(
				'internal_error',
				$this->config->debug ? $e->getMessage() : '服务器内部错误',
				500
			);
		}

		$response = $response->withMeta( $this->buildMeta( $startedAt ) );

		$response->send();
	}

	/**
	 * 汇总本次请求的耗时（毫秒）；debug 模式额外带上查询条数与具体 SQL。
	 *
	 * @return array<string, mixed>
	 */
	private function buildMeta( int $startedAt ): array {
		$meta = array(
			'duration' => round( ( hrtime( true ) - $startedAt ) / 1e6, 3 ),
		);

		$meta = array_merge( $meta, QueryCache::meta() );

		if ( $this->config->debug ) {
			$meta['queries'] = $this->database->queryCount();
			$meta['sql']     = $this->database->loggedSql();
		}

		return $meta;
	}
}
