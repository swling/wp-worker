<?php
declare( strict_types=1 );

/**
 * 外部挂载点：bootstrap.php 在加载函数层后引入本文件。
 *
 * 在这里用 add_filter() / add_action() 注册回调即可定制行为，不必改动 src/ 下的核心代码。
 * worker 模式下本文件只在启动时加载一次；首个请求开始后注册表锁定，不能再注册或移除。
 * 回调里不要依赖单个请求的状态，详见 docs/10-Hook钩子.md。
 *
 * 示例：只放宽登录接口的限流（取消注释即可生效）
 *
 * add_filter( 'wpapi_rate_limit_params', static function ( array $params, string $class ): array {
 *     if ( $class === App\Api\Action\Auth\Login::class ) {
 *         $params['max']    = 100;
 *         $params['window'] = 60;
 *     }
 *
 *     return $params;
 * }, 10, 2 );
 *
 * 示例：响应就绪后做无状态副作用（取消注释即可生效）
 *
 * add_action( 'wpapi_response_ready', static function ( App\Http\Request $request, App\Http\Response $response ): void {
 *     // 只做上报等副作用，不修改响应。
 * }, 10, 2 );
 */
