<style>
	#app-post-form .thumbnail-drop-area {
		border: 1px dashed #dbdbdb;
		border-radius: 4px;
		display: flex;
		align-items: center;
		justify-content: center;
	}
	#app-post-form .tags-input {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 0.5em;
		border-bottom: 1px solid #dbdbdb;
		padding-top: 0.5em;
		min-height: 2.5em;
	}
	#app-post-form .tags-input input.input {
		border: none;
		box-shadow: none;
		flex: 1;
		min-width: 120px;
		padding: 0.25em 0.5em;
	}
	#app-post-form .tags-input input.input:focus {
		outline: none;
		box-shadow: none;
	}
	#app-post-form .tags-input .tag {
		margin-bottom: 0;
		display: flex;
		align-items: center;
	}
</style>
<div id="app-post-form" data-form-fallback="1" v-cloak>
	<form ref="formRef" @submit.prevent="handle_submit" v-if="data_ready">
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">{{ current_type }}</label></div>
			<div class="field-body">
				<thumbnail-card :img-width="80" :img-height="60"
					:crop-width="400" :crop-height="300"
					:post-parent="post.ID" meta-key="_thumbnail_id" :thumbnail="thumbnail"></thumbnail-card>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">Title</label></div>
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
				<!-- TODO: TinyMCE 与正文内图片上传未移植，暂用 textarea -->
				<rich-editor v-model="post.post_content"></rich-editor>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label"></label></div>
			<div class="field-body">
				<textarea class="textarea" v-model="post.post_excerpt" placeholder="Excerpt" rows="1" @input="resizeTextarea($event)"></textarea>
			</div>
		</div>
		<div class="field is-grouped is-grouped-centered">
			<button type="submit" class="button is-primary" :class="{ 'is-loading': submitting }">Submit</button>
		</div>
	</form>
	<div v-if="loading" class="has-text-centered has-text-grey">Loading...</div>
	<div class="notification is-light has-text-centered" :class="{ 'is-danger': has_error }" v-show="msg || link">
		<p v-show="msg">{{ msg }}</p>
		<p v-show="link"><a :href="link" target="_blank">{{ link }}</a></p>
	</div>
	<div class="notification is-light has-text-centered is-danger" v-show="post.post_type === 'revision'">
		<p>Editing revision / Edit the revision</p>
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
