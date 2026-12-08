<?php
/**
 * 统一管理面板入口：全域名共用，不随主题切换。
 *
 * @var array{
 *     request: App\Http\Request,
 *     theme: string,
 *     isAdmin: bool,
 *     route: array{path: string, type: string, params: array{segments: array<int, string>}},
 *     heading?: string
 * } $view
 */
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<title>管理面板</title>
</head>
<body>
<h1>管理面板</h1>
<p><?= htmlspecialchars( $view['heading'] ?? $view['route']['path'], ENT_QUOTES, 'UTF-8' ) ?></p>
<p>path: <?= htmlspecialchars( $view['route']['path'], ENT_QUOTES, 'UTF-8' ) ?></p>
</body>
</html>
