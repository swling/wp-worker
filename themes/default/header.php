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
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars( (string) ( $view['title'] ?? $view['heading'] ?? $view['theme'] . ' · ' . $view['route']['type'] ), ENT_QUOTES, 'UTF-8' ) ?></title>
<?php wkr_head( $view ); ?>
</head>
<body>
<nav class="navbar is-light" role="navigation" aria-label="main navigation">
	<div class="container">
		<div class="navbar-brand">
			<a class="navbar-item" href="<?= home_url() ?>"><?= htmlspecialchars( $view['theme'], ENT_QUOTES, 'UTF-8' ) ?> · <?= __( 'Common header', 'default' ) ?></a>
		</div>
	</div>
</nav>
<main>
<section class="section">
<div class="container">
