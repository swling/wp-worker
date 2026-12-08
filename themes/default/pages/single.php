<?php
/**
 * default 主题内容详情：id 与 slug 按 post_type 声明只出现一个。
 *
 * @var array{
 *     request: App\Http\Request,
 *     theme: string,
 *     isAdmin: bool,
 *     route: array{path: string, type: string, params: array<string, mixed>},
 *     post_type: string,
 *     id?: string,
 *     slug?: string,
 *     post: array<string, mixed>,
 *     meta: array<string, array<int, mixed>>,
 *     terms: array<int, array<string, mixed>>
 * } $view
 */
?>
<h1>default · <?= __( 'Post', 'default' ) ?></h1>
<p>post_type: <?= htmlspecialchars( $view['post_type'], ENT_QUOTES, 'UTF-8' ) ?></p>
<p>id: <?= htmlspecialchars( $view['id'] ?? '-', ENT_QUOTES, 'UTF-8' ) ?></p>
<p>slug: <?= htmlspecialchars( $view['slug'] ?? '-', ENT_QUOTES, 'UTF-8' ) ?></p>
<p>title: <?= htmlspecialchars( (string) $view['post']['post_title'], ENT_QUOTES, 'UTF-8' ) ?></p>
<p>content: <?= $view['post']['post_content']; ?></p>
<ul>
<?php foreach ( $view['meta'] as $key => $values ) : ?>
	<li><?= htmlspecialchars( $key, ENT_QUOTES, 'UTF-8' ) ?>: <?= htmlspecialchars( wkr_meta_value( $values ), ENT_QUOTES, 'UTF-8' ) ?></li>
<?php endforeach; ?>
</ul>
<ul>
<?php foreach ( $view['terms'] as $term ) : ?>
	<li><a href="<?= wkr_term_link( $term ) ?>"><?= htmlspecialchars( (string) $term['name'], ENT_QUOTES, 'UTF-8' ) ?></a></li>
<?php endforeach; ?>
</ul>
