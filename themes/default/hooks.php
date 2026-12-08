<?php
declare( strict_types=1 );

/**
 * 演示：default 主题给 posts 查询 SQL 加标记，方便在日志里确认加载的是哪个主题。
 * 启动时按 WKR_THEME 选定并只加载一次，不再是每请求引入。
 */
add_filter( 'wkr_posts_request', static fn ( string $sql ): string => $sql . ' /* theme:default */' );

// 主题通过 wkr_admin_menu 把自己的模块入口加进面板菜单，id 对应主题模块类。
add_filter(
	'wkr_admin_menu',
	static function ( array $menu ): array {
		$menu[] = array(
			'id'    => 'extra/demo',
			'label' => __( 'Theme demo', 'wkr' ),
			'group' => __( 'Manage', 'wkr' ),
			'icon'  => 'puzzle-piece',
		);

		return $menu;
	}
);
