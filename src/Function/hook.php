<?php
declare( strict_types=1 );

use App\Hook\Registry;

/**
 * 钩子函数层：提供与 WordPress 同名的 action / filter 函数，供外部挂载代码定制行为，
 * 不必改动 src/ 下的核心代码。
 *
 * 两类 hook 共用注册表与优先级语义；filter 用返回值传递数据，action 执行通知、上报等附加处理。
 * 注册只能在请求处理开始前完成，首个请求开始后 add_* / remove_* 会抛异常，
 * 避免 worker 常驻进程把回调泄漏到后续请求。
 *
 * 仅在独立服务中使用：与 WordPress 核心同时加载会产生同名函数冲突。
 */

/**
 * 注册过滤器回调。
 */
function add_filter( string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1 ): void {
	Registry::add( $tag, $callback, $priority, $acceptedArgs );
}

/**
 * 移除已注册的过滤器回调。
 */
function remove_filter( string $tag, callable $callback, int $priority = 10 ): bool {
	return Registry::remove( $tag, $callback, $priority );
}

/**
 * 按标签依次执行过滤器回调，返回最终值。
 *
 * @param mixed ...$args 传给回调的附加参数，受各回调的 acceptedArgs 限制。
 */
function apply_filters( string $tag, mixed $value, mixed ...$args ): mixed {
	return Registry::apply( $tag, $value, ...$args );
}

/**
 * 注册动作回调。
 */
function add_action( string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1 ): void {
	Registry::add( $tag, $callback, $priority, $acceptedArgs );
}

/**
 * 移除已注册的动作回调。
 */
function remove_action( string $tag, callable $callback, int $priority = 10 ): bool {
	return Registry::remove( $tag, $callback, $priority );
}

/**
 * 触发动作：按标签依次执行回调，不接收返回值。
 *
 * 单个回调抛异常只记日志，不影响其它回调与本次请求。
 *
 * @param mixed ...$args 传给回调的参数，受各回调的 acceptedArgs 限制。
 */
function do_action( string $tag, mixed ...$args ): void {
	Registry::doAction( $tag, ...$args );
}
