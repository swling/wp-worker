<?php
/**
 * default 主题分类列表：term 与该分类关联 post_type 下的文章。
 *
 * @var array{
 *     request: App\Http\Request,
 *     theme: string,
 *     isAdmin: bool,
 *     route: array{path: string, type: string, params: array<string, mixed>},
 *     taxonomy: string,
 *     slug: string,
 *     term: array<string, mixed>,
 *     posts: array<int, array<string, mixed>>,
 *     paged: int,
 *     has_more: bool
 * } $view
 */
?>
<h1 class="title">default · <?= __( 'Archive', 'default' ) ?></h1>
<p class="subtitle">
	taxonomy: <?= htmlspecialchars( $view['taxonomy'], ENT_QUOTES, 'UTF-8' ) ?> ·
	slug: <?= htmlspecialchars( $view['slug'], ENT_QUOTES, 'UTF-8' ) ?> ·
	term: <?= htmlspecialchars( (string) $view['term']['name'], ENT_QUOTES, 'UTF-8' ) ?>
</p>
<div class="post-list">
<?php foreach ( $view['posts'] as $post ) : ?>
	<article class="box post-item">
		<div class="is-flex is-align-items-start">
			<div class="mr-3 post-thumb" style="flex-shrink:0;">
			<?php if ( ! empty( $post['thumbnail'] ) ) : ?>
				<figure class="image is-48x48">
					<img src="<?= htmlspecialchars( (string) $post['thumbnail'], ENT_QUOTES, 'UTF-8' ) ?>" alt="<?= htmlspecialchars( (string) $post['post_title'], ENT_QUOTES, 'UTF-8' ) ?>" width="48" height="48" style="object-fit:cover;">
				</figure>
			<?php else : ?>
				<div class="has-background-light has-text-grey is-flex is-align-items-center is-justify-content-center" style="width:48px;height:48px;">
					<i class="fas fa-image"></i>
				</div>
			<?php endif; ?>
			</div>
			<div style="min-width:0;">
				<h2 class="title is-5">
					<a href="<?= wkr_permalink( $post ) ?>"><?= htmlspecialchars( (string) $post['post_title'], ENT_QUOTES, 'UTF-8' ) ?></a>
				</h2>
				<div class="post-views is-size-7 has-text-grey">
					<span class="mr-3"><i class="fas fa-eye mr-1"></i><?= (int) ( $post['total_views'] ?? 0 ) ?></span>
				</div>
			</div>
		</div>
		<div class="post-terms mt-2">
		<?php foreach ( $post['terms'] ?? array() as $taxonomy => $terms ) : ?>
			<?php foreach ( $terms as $term ) : ?>
				<?php $term['taxonomy'] = $taxonomy; ?>
				<a class="tag is-link is-light" href="<?= wkr_term_link( $term ) ?>"><?= htmlspecialchars( (string) $term['name'], ENT_QUOTES, 'UTF-8' ) ?></a>
			<?php endforeach; ?>
		<?php endforeach; ?>
		</div>
		<div class="post-meta">
		<?php foreach ( $post['meta'] ?? array() as $key => $values ) : ?>
			<span class="tag is-info is-light"><?= htmlspecialchars( $key . '=' . wkr_meta_value( $values ), ENT_QUOTES, 'UTF-8' ) ?></span>
		<?php endforeach; ?>
		</div>
	</article>
<?php endforeach; ?>
</div>
<nav class="pagination" role="navigation" aria-label="pagination">
<?php if ( $view['paged'] > 1 ) : ?>
	<a class="pagination-previous" href="<?= wkr_paged_url( $view['paged'] - 1 ) ?>"><?= __( 'Previous', 'default' ) ?></a>
<?php endif; ?>
<?php if ( $view['has_more'] ) : ?>
	<a class="pagination-next" href="<?= wkr_paged_url( $view['paged'] + 1 ) ?>"><?= __( 'Next', 'default' ) ?></a>
<?php endif; ?>
</nav>
