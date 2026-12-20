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
$styleMtime = filemtime( __DIR__ . '/style.css' );
$styleQuery = $styleMtime === false ? '' : '?v=' . $styleMtime;
?>
<!doctype html>
<html lang="<?= htmlspecialchars( wkr_locale(), ENT_QUOTES, 'UTF-8' ) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars( (string) ( $view['title'] ?? $view['heading'] ?? $view['theme'] . ' · ' . $view['route']['type'] ), ENT_QUOTES, 'UTF-8' ) ?></title>
<link rel="stylesheet" href="<?= wkr_asset( '/assets/css/bulma.min.css' ) ?>">
<link rel="stylesheet" href="<?= wkr_asset( '/assets/fontawesome/7.3.1/css/all.min.css' ) ?>">
<link rel="stylesheet" href="/themes/<?= htmlspecialchars( $view['theme'], ENT_QUOTES, 'UTF-8' ) ?>/style.css<?= $styleQuery ?>">
</head>
<body>
<nav class="navbar is-light" role="navigation" aria-label="main navigation">
	<div class="container">
		<div class="navbar-brand">
			<a class="navbar-item" href="/"><?= htmlspecialchars( $view['theme'], ENT_QUOTES, 'UTF-8' ) ?> · <?= __( 'Common header', 'default' ) ?></a>
		</div>
	</div>
</nav>
<main>
<section class="section">
<div class="container">
