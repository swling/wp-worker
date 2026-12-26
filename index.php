<?php
declare( strict_types=1 );

require __DIR__ . '/bootstrap.php';

// FrankenPHP 在 worker 进程中注入 $_SERVER['FRANKENPHP_WORKER']，HTTP worker 的值为 '1'；
// FPM / CLI 下不存在。必须在读取任何请求级 superglobal 之前判断。
$isWorker = ( $_SERVER['FRANKENPHP_WORKER'] ?? '' ) === '1';

// 站点未安装（缺少 config.php）：把本次请求交给安装脚本，不在此装配应用、也不进入 worker 循环。
if ( ! is_file( __DIR__ . '/config.php' ) ) {
	require __DIR__ . '/install.php';
	return;
}

// 应用只装配一次：worker 模式下由所有请求共享，启动失败时直接终止，不进入请求循环。
try {
	$app = \App\Application::create();
} catch ( \Throwable $e ) {
	// 启动期错误（如缺少 config.php）：输出纯文本提示，避免泄露堆栈或进入 worker 循环。
	http_response_code( 500 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo 'Application failed to start:' . $e->getMessage() . PHP_EOL;
	error_log( (string) $e );

	// worker 以非零码退出，让 FrankenPHP 按指数退避重启；避免退出码 0 触发的快速重启风暴。
	if ( $isWorker ) {
		exit( 1 );
	}

	return;
}

// 单个请求处理器：把异常收敛为统一 500，避免 worker 因未捕获异常退出。
$handler = static function () use ( $app ): void {
	try {
		$app->handle();
	} catch ( \Throwable $e ) {
		// worker 模式下 set_exception_handler 只在脚本结束时触发，漏网异常在此显式交给 Logger 落盘。
		\App\Logging\Logger::exception( $e );

		http_response_code( 500 );
		echo 'Internal Server Error: ' . $e->getMessage();
	}
};

// worker 模式循环。$isWorker 已在脚本顶部、请求级 superglobal 覆盖前判定。
// MAX_REQUESTS 必须在循环前读取：首次调用后 $_SERVER 会被替换为请求级数据。
if ( $isWorker && function_exists( 'frankenphp_handle_request' ) ) {
	$maxRequests = (int) ( $_SERVER['MAX_REQUESTS'] ?? 0 );

	while ( frankenphp_handle_request( $handler ) ) {
		// 清理由更早请求遗留的引擎状态；FrankenPHP 不重置 $_ENV 与随机数生成器。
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
		if ( $maxRequests > 0 && \App\Application::requestCount() >= $maxRequests ) {
			break;
		}
	}

	return;
}

// 非 worker 模式（CLI / PHP-FPM）只处理一次请求。
$handler();
