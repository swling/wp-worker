<?php
declare( strict_types=1 );

/**
 * 演示：default 主题给 posts 查询 SQL 加标记，方便在日志里确认加载的是哪个主题。
 * 启动时按 WPAPI_THEME 选定并只加载一次，不再是每请求引入。
 */
add_filter( 'wpapi_posts_request', static fn ( string $sql ): string => $sql . ' /* theme:default */' );
