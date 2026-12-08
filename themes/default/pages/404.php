<?php
/**
 * default 主题 404 占位页。
 *
 * @var array{
 *     request: App\Http\Request,
 *     theme: string,
 *     isAdmin: bool,
 *     route: array{path: string, type: string, params: array<string, mixed>}
 * } $view
 */
?>
<h1>default · 404</h1>
<p><?= htmlspecialchars( $view['route']['path'], ENT_QUOTES, 'UTF-8' ) ?></p>
