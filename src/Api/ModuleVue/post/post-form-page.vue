<div id="app-post-form" data-form-type="page" v-cloak>
	<form ref="formRef" @submit.prevent="handle_submit" v-if="data_ready">
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">{{ i18n.title }}</label></div>
			<div class="field-body">
				<input type="text" class="input" v-model="post.post_title" :placeholder="`ID ${post.ID}`" required />
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">{{ i18n.slug }}</label></div>
			<div class="field-body">
				<input type="text" class="input" v-model="post.post_name" :placeholder="i18n.postSlug" required />
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">{{ i18n.template }}</label></div>
			<div class="field-body">
				<!-- TODO: 主题的页面模板清单未移植，先按字符串读写 _wp_page_template -->
				<input type="text" class="input" v-model="page_template" :placeholder="i18n.pageTemplate" />
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label"></label></div>
			<div class="field-body">
				<rich-editor v-model="post.post_content" v-model:post_id="post.ID" :parent_node="parent_node"></rich-editor>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label"></label></div>
			<div class="field-body">
				<textarea class="textarea" v-model="post.post_excerpt" :placeholder="i18n.excerpt" rows="1" @input="resizeTextarea($event)"></textarea>
			</div>
		</div>
		<div class="field is-grouped is-grouped-centered">
			<button type="submit" class="button" :class="[ `is-${wkr.color.primary}`, { 'is-loading': submitting } ]">{{ i18n.submit }}</button>
		</div>
	</form>
	<div v-if="loading" class="has-text-centered has-text-grey">{{ i18n.loading }}</div>
	<div class="notification is-light has-text-centered mt-3" :class="{ 'is-danger': has_error }" v-show="msg || link || revisionEditLink">
		<p v-show="msg">{{ msg }}</p>
		<p v-show="revisionEditLink"><a :href="revisionEditLink" target="_blank">{{ i18n.reedit }}</a></p>
		<p v-show="link"><a :href="link" target="_blank">{{ i18n.viewPost }}</a></p>
	</div>
</div>
<script>
{
	// 页面专用表单：比通用表单多 slug 与页面模板字段，演示按 post_type 选模板的机制。
	class PagePostEditor extends PostFormComponent {
		data() {
			const base = super.data();
			base.page_template = '';
			return base;
		}

		init_data(data) {
			super.init_data(data);
			this.page_template = this.meta._wp_page_template || '';
		}

		get_meta_data() {
			return { _wp_page_template: this.page_template };
		}
	}

	const mountPoint = '#app-post-form';
	const editor = new PagePostEditor(mountPoint);
	wkr_mount_vue(mountPoint, editor.toVueComponent());
}
</script>
