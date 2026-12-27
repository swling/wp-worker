<?php
declare( strict_types=1 );

use App\Application;
use App\Logging\Logger;

require __DIR__ . '/bootstrap.php';

/**
 * FrankenPHP 在 worker 进程注入 FRANKENPHP_WORKER='1'，FPM / CLI 下不存在。
 * 必须在请求级 $_SERVER 覆盖启动期环境之前判定。
 */
$isWorker = ( $_SERVER['FRANKENPHP_WORKER'] ?? '' ) === '1';

/**
 * 应用实例在 worker 生命周期内只装配一次；config.php 可能由同一 worker 的安装 POST 写出，
 * 因此未安装时延迟到后续请求装配。
 */
$app = null;

/**
 * 单次请求处理器：未安装时转交 install.php，已安装时懒装配 Application 并处理请求；
 * 漏网异常收敛为统一 500，避免 worker 因未捕获异常退出。
 */
$handler = static function () use ( &$app ): void {
	try {
		/**
		 * 未安装时把本次请求交给安装脚本，由它判入口 / 已装 / 提交。
		 * 转交必须留在处理器内：FrankenPHP 要求 worker 启动时到达
		 * frankenphp_handle_request()，提前 return 会导致整个服务起不来。
		 */
		if ( ! is_file( __DIR__ . '/config.php' ) ) {
			require __DIR__ . '/install.php';
			return;
		}

		if ( ! ( $app instanceof Application ) ) {
			try {
				$app = Application::create();
			} catch ( \Throwable $e ) {
				/**
				 * 装配失败（如 config.php 必填项为空）输出纯文本提示，避免泄露堆栈；
				 * 不终止 worker，修正配置后由下一请求重新装配。
				 */
				http_response_code( 500 );
				header( 'Content-Type: text/plain; charset=utf-8' );
				echo 'Application failed to start:' . $e->getMessage() . PHP_EOL;
				error_log( (string) $e );
				return;
			}
		}

		$app->handle();
	} catch ( \Throwable $e ) {
		// worker 模式下 set_exception_handler 只在脚本结束时触发，漏网异常在此显式交给 Logger 落盘。
		Logger::exception( $e );

		http_response_code( 500 );
		echo 'Internal Server Error: ' . $e->getMessage();
	}
};

/**
 * worker 模式循环：$isWorker 已在脚本顶部判定，MAX_REQUESTS 必须在循环前读取，
 * 首次调用后 $_SERVER 会被替换为请求级数据。
 */
if ( $isWorker && function_exists( 'frankenphp_handle_request' ) ) {
	$maxRequests = (int) ( $_SERVER['MAX_REQUESTS'] ?? 0 );

	while ( frankenphp_handle_request( $handler ) ) {
		/**
		 * 清理由更早请求遗留的引擎状态；FrankenPHP 不重置最近错误、随机数种子与扩展错误队列。
		 */
		error_clear_last();

		if ( function_exists( 'libxml_clear_errors' ) ) {
			libxml_clear_errors();
		}

		if ( function_exists( 'http_clear_last_response_headers' ) ) {
			http_clear_last_response_headers();
		}

		mt_srand();

		// 循环引用在请求结束后回收，避免析构逻辑污染下一个请求的输出。
		gc_collect_cycles();

		// 达到上限后正常退出，由 FrankenPHP 拉起新 worker，释放累积的内存。
		if ( $maxRequests > 0 && Application::requestCount() >= $maxRequests ) {
			break;
		}
	}

	return;
}

// 非 worker 模式（CLI / PHP-FPM）只处理一次请求。
$handler();
