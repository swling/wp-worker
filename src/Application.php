<?php
declare( strict_types=1 );

namespace App;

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
		$this->router   = new Router( $this->database );
	}

	/**
	 * 启动期工厂：检查并读取 config.php，构造不可变配置与应用实例。
	 *
	 * @throws RuntimeException 配置文件缺失时中断启动。
	 */
	public static function create(): static {
		$path = __DIR__ . '/../config.php';

		// 缺失配置时尽早失败，避免 worker 进入请求循环后反复报错。
		if ( ! is_file( $path ) ) {
			throw new RuntimeException(
				'缺少配置文件 config.php：请复制 config-simple.php 为 config.php，并填写数据库配置。'
			);
		}

		$config = require $path;

		// 配置结构异常时退回空数组，由 Config 统一校验必填项并给出明确错误。
		return new static( Config::fromArray( is_array( $config ) ? $config : array() ) );
	}

	/**
	 * 单个请求入口：构造请求、分发路由、统一兜底异常并输出响应。
	 */
	public function handle(): void {
		$startedAt = hrtime( true );
		$this->database->resetLog();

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

		if ( $this->config->debug ) {
			$meta['queries'] = $this->database->queryCount();
			$meta['sql']     = $this->database->loggedSql();
		}

		return $meta;
	}
}
