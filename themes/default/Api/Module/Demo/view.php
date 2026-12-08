<?php
declare( strict_types=1 );

/**
 * 主题新增模块模板：静态文案在 PHP 侧按主题域翻译。
 * @var array<string, mixed> $view
 */
?>
<section class="box">
	<h2 class="title is-5"><?= esc_html__( 'Theme module', 'default' ) ?></h2>
	<p class="is-size-7"><?= esc_html__( 'Send data to an action defined in the current theme.', 'default' ) ?></p>
	<form class="mt-3" @submit.prevent="callAction">
		<div class="field has-addons">
			<div class="control is-expanded">
				<input class="input" v-model="message" placeholder="<?= esc_attr__( 'Message', 'default' ) ?>">
			</div>
			<div class="control">
				<button class="button is-link" :disabled="busy"><?= esc_html__( 'Send to theme action', 'default' ) ?></button>
			</div>
		</div>
	</form>
	<pre class="mt-3" v-if="result">{{ result }}</pre>
</section>
