<?php
declare( strict_types=1 );

// 附件存储扩展点：注册 OSS URL 改写与远端删除两条钩子；生效与否由回调内新建实例按当前站点判断。
// 换存储后端时替换这一行即可。
\App\Service\OssService::registerHooks();

// head 默认输出：全局 JS 数据、公共样式、[v-cloak] 内联样式与页面按需资源都挂在 wkr_head 上，主题可用 remove_action 替换。
add_action( 'wkr_head', 'wkr_head_global_data' );
add_action( 'wkr_head', 'wkr_head_common_styles' );
add_action( 'wkr_head', 'wkr_head_inline_styles' );
add_action( 'wkr_head', 'wkr_head_page_assets' );

/**
 * 外部挂载点：bootstrap.php 在加载函数层后引入本文件。
 *
 * 在这里用 add_filter() / add_action() 注册回调即可定制行为，不必改动 src/ 下的核心代码。
 * worker 模式下本文件只在启动时加载一次；首个请求开始后注册表锁定，不能再注册或移除。
 * 回调里不要依赖单个请求的状态，详见 docs/10-Hook钩子.md。
 *
 * 示例：只放宽登录接口的限流（取消注释即可生效）
 *
 * add_filter( 'wkr_rate_limit_params', static function ( array $params, string $class ): array {
 *     if ( $class === App\Api\Action\Auth\Login::class ) {
 *         $params['max']    = 100;
 *         $params['window'] = 60;
 *     }
 *
 *     return $params;
 * }, 10, 2 );
 *
 * 示例：Redis 连接参数默认写在 RedisConnection 类内，指向非默认实例时覆盖（取消注释即可生效）
 *
 * add_filter( 'wkr_redis_connection_params', static function ( array $params, App\Config $config ): array {
 *     $params['host'] = '10.0.0.2';
 *     $params['port'] = 6380;
 *
 *     return $params;
 * }, 10, 2 );
 *
 * 示例：响应就绪后执行附加处理（取消注释即可生效）
 *
 * add_action( 'wkr_response_ready', static function ( App\Http\Request $request, App\Http\Response $response ): void {
 *     // 上报本次请求的路径与状态码，不改响应。
 * }, 10, 2 );
 *
 * 示例：执行前改写查询参数（取消注释即可生效）
 *
 * add_filter( 'wkr_posts_pre_query', static function ( array $args ): array {
 *     $args['post_type'] = 'page';
 *
 *     return $args;
 * } );
 */

/**
 * 浏览量排序：认 orderby=total_views，JOIN 统计表并把排序片段换成限定表达式。
 * 排序片段由 OrderQuery 先行拼好（裸字段名会补本表前缀），这里按同一参数改写；
 * 只认参数、不判断内容类型。
 * 统计表由外部写入，不进列表缓存依赖表，排序结果在缓存 TTL 内保持旧值。
 */
add_filter( 'wkr_posts_clauses', static function ( array $clauses, array $args ): array {
	if ( ( $args['orderby'] ?? '' ) !== 'total_views' ) {
		return $clauses;
	}

	global $wpdb;
	$analyses = $wpdb->prefix . 'wnd_analyses';
	$clauses['join'] .= ' INNER JOIN ' . $analyses . ' pa ON ' . $wpdb->posts . '.ID = pa.post_id';

	$order = strtoupper( (string) ( $args['order'] ?? 'DESC' ) );

	if ( $order !== 'ASC' ) {
		$order = 'DESC';
	}

	$clauses['orderby'] = 'pa.total_views ' . $order;

	return $clauses;
}, 10, 2 );

/**
 * 应用示例：搜索词只匹配文章标题，不匹配正文。
 *
 * PostsFieldQuery 默认在 title / content 两列做 LIKE。这里按同样的参数重建整段搜索条件，
 * 把 where 里的原始片段精确替换为只查 title 的条件；第二参数为本次查询参数，需 acceptedArgs=2。
 * 不用正则改已插值的 SQL，避免搜索词里含引号或 OR 时误伤。
 */
add_filter( 'wkr_posts_clauses', static function ( array $clauses, array $args ): array {
	$search = (string) ( $args['s'] ?? '' );

	if ( $search === '' ) {
		return $clauses;
	}

	$wpdb   = $GLOBALS['wpdb'];
	$table  = $wpdb->posts;
	$like   = '%' . $wpdb->esc_like( $search ) . '%';
	$escape = '\\';

	$original = $wpdb->prepare(
		'( ' . $table . '.post_title LIKE %s ESCAPE %s OR ' . $table . '.post_content LIKE %s ESCAPE %s )',
		array( $like, $escape, $like, $escape )
	);
	$titleOnly = $wpdb->prepare(
		$table . '.post_title LIKE %s ESCAPE %s',
		array( $like, $escape )
	);

	if ( $original === null || $titleOnly === null ) {
		return $clauses;
	}

	$clauses['where'] = str_replace( $original, $titleOnly, $clauses['where'] );

	return $clauses;
}, 10, 2 );

/**
 * 应用示例：接口输出时只公开指定 meta，其余一律不对外输出。
 *
 * 回调第一个参数是上一轮过滤器的白名单（默认为空数组），这里直接返回要公开的键。
 * user 侧放行 description 与 wnd_meta，post 侧只放行 wnd_meta。
 */
add_filter( 'wkr_users_public_meta', static fn ( array $keys ): array => array( 'description', 'wnd_meta' ) );
add_filter( 'wkr_posts_public_meta', static fn ( array $keys ): array => array( 'wnd_meta' ) );
