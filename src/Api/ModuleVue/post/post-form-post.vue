<div id="app-post-form" data-form-fallback="1" v-cloak>
	<div class="notification is-light has-text-centered is-danger mt-3" v-show="post.post_type === 'revision'">
		<p>{{ i18n.editingRevision }}</p>
	</div>
	<form ref="formRef" @submit.prevent="handle_submit" v-if="data_ready">
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label"></label></div>
			<div class="field-body">
				<thumbnail-card :img-width="80" :img-height="60"
					:crop-width="400" :crop-height="300"
					:post-parent="post.ID" meta-key="_thumbnail_id" :thumbnail="thumbnail"></thumbnail-card>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">{{ i18n.title }}</label></div>
			<div class="field-body">
				<input type="text" class="input" v-model="post.post_title" :placeholder="`ID ${post.ID}`" required />
			</div>
		</div>

		<paid-content :post-parent="post.ID" :price="meta.price || 0" :file-id="file_id" :file-url="file_url"
			@update:price="meta.price = $event"></paid-content>

		<!-- 分类法字段由后端按当前 post_type 声明下发，层级项用联动下拉，非层级项用标签输入 -->
		<div v-for="tax in taxonomy_fields" :key="tax.name" class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">{{ tax.label }}</label></div>
			<div class="field-body">
				<multi-level-dropdown v-if="tax.hierarchical" :options="tax.options" v-model="tax.selected"></multi-level-dropdown>
				<tags-input v-else :options="tax.options" :max-tags="3" v-model="tax.selected"></tags-input>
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
	<div class="notification is-success is-light has-text-centered mt-3" :class="{ 'is-danger': has_error }" v-show="msg || link || revisionEditLink">
		<p v-show="msg">{{ msg }}</p>
		<p v-show="revisionEditLink"><a :href="revisionEditLink" target="_blank">{{ i18n.reedit }}</a></p>
		<p v-show="link"><a :href="link" target="_blank">{{ i18n.viewPost }}</a></p>
	</div>
</div>
<script>
{
	// 通用表单：按后端下发的 taxonomies 声明动态挂载分类法字段，未声明专用模板的类型走这里。
	class DefaultPostEditor extends PostFormComponent {
		data() {
			const base = super.data();
			base.taxonomy_fields = [];
			return base;
		}

		init_data(data) {
			super.init_data(data);

			const fields = [];
			(module_data.taxonomies || []).forEach(tax => {
				const ready = tax.hierarchical
					? this.processCatOptions(data.term_options[tax.name] || [], data.terms[tax.name] || [])
					: this.processTagOptions(data.term_options[tax.name] || [], data.terms[tax.name] || []);
				fields.push({
					name: tax.name,
					label: tax.label,
					hierarchical: tax.hierarchical,
					options: ready.options,
					selected: ready.selected,
				});
			});
			this.taxonomy_fields = fields;
		}

		get_meta_data() {
			return {
				price: this.meta.price,
			};
		}

		get_term_data() {
			const terms = {};
			this.taxonomy_fields.forEach(tax => {
				terms[tax.name] = tax.selected;
			});
			return terms;
		}
	}

	const mountPoint = '#app-post-form';
	const editor = new DefaultPostEditor(mountPoint);
	wkr_mount_vue(mountPoint, editor.toVueComponent());
}
</script>
