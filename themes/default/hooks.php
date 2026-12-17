<?php
declare( strict_types=1 );

/**
 * 演示：default 主题给 posts 查询 SQL 加标记，方便在日志里确认加载的是哪个主题。
 * 启动时按 WKR_THEME 选定并只加载一次，不再是每请求引入。
 */
add_filter( 'wkr_posts_request', static fn ( string $sql ): string => $sql . ' /* theme:default */' );

/**
 * radio 类型 post 的列表默认按浏览量倒序。
 *
 * pre_query 只对未显式指定 orderby 的 radio 查询设带表别名限定的完整表达式
 * pa.total_views（底层信任内部调用方，原样进入 ORDER BY；随最终参数进缓存键），
 * clauses 负责 JOIN 统计表。两步查询共用同一份 clauses，JOIN 对 ID 与回表都生效。
 * 统计表由外部写入，不进列表缓存依赖表，排序结果在缓存 TTL（默认 300 秒）内保持旧值。
 */
add_filter( 'wkr_posts_pre_query', static function ( array $args ): array {
	$types = $args['post_type'] ?? 'post';
	$types = is_array( $types ) ? $types : array( $types );

	if ( ! in_array( 'radio', $types, true ) || isset( $args['orderby'] ) ) {
		return $args;
	}

	$args['orderby'] = 'pa.total_views';
	$args['order']   = 'DESC';

	return $args;
} );

add_filter( 'wkr_posts_clauses', static function ( array $clauses, array $args ): array {
	if ( ( $args['orderby'] ?? '' ) !== 'pa.total_views' ) {
		return $clauses;
	}

	global $wpdb;
	$analyses = $wpdb->prefix . 'wnd_analyses';
	$clauses['join'] .= ' INNER JOIN ' . $analyses . ' pa ON ' . $wpdb->posts . '.ID = pa.post_id';

	return $clauses;
}, 10, 2 );

// 主题把自己的模块加进面板菜单：走既有的 wkr_admin_menu 钩子，只追加 $模块::menuItem()——
// id/label/group/icon 全部来自模块 menuConfig()（Demo::menuConfig()），主题类名带 App\Theme 前缀，
// menuItem 会自动加 extra/ 前缀（Demo → extra/demo → /api/extra/module/demo），无需在此手抄字段。
add_filter(
	'wkr_admin_menu',
	static function ( array $menu ): array {
		$menu[] = \App\Theme\Api\Module\Demo::menuItem();

		return $menu;
	}
);
