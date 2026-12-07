<?php
declare( strict_types=1 );

/**
 * 演示：classic 主题对同一个钩子写完全不同的代码。
 * 启动时按 WPAPI_THEME 选定并只加载一次，不再是每请求引入。
 */
add_filter( 'wpapi_posts_request', static fn ( string $sql ): string => $sql . ' /* theme:classic */' );