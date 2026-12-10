<?php
/**
 * default 主题公共头部，所有前端页面共用。
 *
 * @var array{
 *     request: App\Http\Request,
 *     theme: string,
 *     isAdmin: bool,
 *     route: array{path: string, type: string, params: array<string, mixed>},
 *     title?: string,
 *     heading?: string
 * } $view
 */
?>
<!doctype html>
<html lang="<?= htmlspecialchars( wkr_locale(), ENT_QUOTES, 'UTF-8' ) ?>">
<head>
<meta charset="utf-8">
<title><?= htmlspecialchars( (string) ( $view['title'] ?? $view['heading'] ?? $view['theme'] . ' · ' . $view['route']['type'] ), ENT_QUOTES, 'UTF-8' ) ?></title>
</head>
<body>
<header>
	<a href="/"><?= htmlspecialchars( $view['theme'], ENT_QUOTES, 'UTF-8' ) ?> · <?= __( 'Common header', 'default' ) ?></a>
</header>
<main>
