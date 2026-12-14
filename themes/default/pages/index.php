<?php
/**
 * default 主题首页：展示 home_post_types 配置的最新文章。
 *
 * @var array{
 *     request: App\Http\Request,
 *     theme: string,
 *     isAdmin: bool,
 *     route: array{path: string, type: string, params: array<string, mixed>},
 *     posts: array<int, array<string, mixed>>,
 *     paged: int,
 *     has_more: bool,
 *     heading?: string
 * } $view
 */
?>
<h1>default · <?= __( 'Home', 'default' ) ?></h1>
<p><?= htmlspecialchars( $view['heading'] ?? $view['route']['path'], ENT_QUOTES, 'UTF-8' ) ?></p>
<ul>
<?php foreach ( $view['posts'] as $post ) : ?>
	<li>
		<a href="<?= wkr_permalink( $post ) ?>"><?= htmlspecialchars( (string) $post['post_title'], ENT_QUOTES, 'UTF-8' ) ?></a>
		<?php foreach ( $post['terms'] ?? array() as $terms ) : ?>
			<?php foreach ( $terms as $term ) : ?>
				<span class="term"><?= htmlspecialchars( (string) $term['name'], ENT_QUOTES, 'UTF-8' ) ?></span>
			<?php endforeach; ?>
		<?php endforeach; ?>
		<?php foreach ( $post['meta'] ?? array() as $key => $values ) : ?>
			<span class="meta"><?= htmlspecialchars( $key . '=' . wkr_meta_value( $values ), ENT_QUOTES, 'UTF-8' ) ?></span>
		<?php endforeach; ?>
	</li>
<?php endforeach; ?>
</ul>
<nav>
<?php if ( $view['paged'] > 1 ) : ?>
	<a href="<?= wkr_paged_url( $view['paged'] - 1 ) ?>"><?= __( 'Previous', 'default' ) ?></a>
<?php endif; ?>
<?php if ( $view['has_more'] ) : ?>
	<a href="<?= wkr_paged_url( $view['paged'] + 1 ) ?>"><?= __( 'Next', 'default' ) ?></a>
<?php endif; ?>
</nav>
