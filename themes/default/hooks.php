<?php
declare( strict_types=1 );

/**
 * 演示：default 主题给 posts 查询 SQL 加标记，方便在日志里确认加载的是哪个主题。
 * 启动时按 WKR_THEME 选定并只加载一次，不再是每请求引入。
 */
add_filter( 'wkr_posts_request', static fn ( string $sql ): string => $sql . ' /* theme:default */' );

/**
 * 主题的 radio 列表默认按浏览量倒序：未显式指定排序时设内部表达式，
 * JOIN 由项目 default-hooks.php 的 clauses 钩子接手。
 */
add_filter( 'wkr_posts_pre_query', static function ( array $args ): array {
	if ( isset( $args['orderby'] ) ) {
		return $args;
	}

	$types = $args['post_type'] ?? 'post';
	$types = is_array( $types ) ? $types : array( $types );

	if ( ! in_array( 'radio', $types, true ) ) {
		return $args;
	}

	$args['orderby'] = 'total_views';
	// $args['order']   = 'DESC';

	return $args;
} );

// 主题把自己的模块加进面板菜单：走既有的 wkr_admin_menu 钩子，只追加 $模块::getMenuItem()——
// id/label/group/icon 全部来自模块 getMenuConfig()（Demo::getMenuConfig()），主题类名带 App\Theme 前缀，
// getMenuItem 会自动加 extra/ 前缀（Demo → extra/demo → /api/extra/module/demo），无需在此手抄字段。
add_filter(
	'wkr_admin_menu',
	static function ( array $menu ): array {
		$menu[] = \App\Theme\Api\Module\Demo::getMenuItem();

		return $menu;
	}
);
