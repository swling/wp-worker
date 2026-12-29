<div id="term-form-app" v-cloak>
	<form @submit.prevent="submit">
		<h2 class="title is-6 mb-4">{{ i18n.editTerm }}: {{ taxonomyLabel }}</h2>
		<div v-if="error" class="notification is-danger is-light">
			<button class="delete" type="button" :aria-label="i18n.cancel" @click="error = ''"></button>
			{{ error }}
		</div>

		<div class="field">
			<label class="label">{{ i18n.name }}</label>
			<div class="control">
				<input class="input" type="text" v-model="form.name" required>
			</div>
		</div>
		<div class="field">
			<label class="label">{{ i18n.slug }}</label>
			<div class="control">
				<input class="input" type="text" v-model="form.slug" required>
			</div>
		</div>
		<div class="field" v-if="hierarchical">
			<label class="label">{{ i18n.parent }}</label>
			<div class="control">
				<div class="select is-fullwidth">
					<select v-model.number="form.parent" :disabled="optionsLoading">
						<option :value="0">{{ i18n.none }}</option>
						<option v-for="option in parentOptions" :key="option.term_id" :value="option.term_id">
							{{ '— '.repeat(option.depth) + option.name }}
						</option>
					</select>
				</div>
			</div>
		</div>
		<div class="field">
			<label class="label">{{ i18n.description }}</label>
			<div class="control">
				<textarea class="textarea" rows="3" v-model="form.description"></textarea>
			</div>
		</div>

		<div class="field is-grouped is-grouped-centered mt-4">
			<div class="control">
				<button class="button" type="submit" :disabled="busy"
					:class="[ `is-${wkr.color.primary}`, { 'is-loading': busy } ]">
					{{ busy ? i18n.saving : i18n.save }}
				</button>
			</div>
			<div class="control">
				<button class="button" type="button" @click="close">{{ i18n.cancel }}</button>
			</div>
		</div>
	</form>
</div>
<script>
{
	const seed = typeof module_data === 'undefined' ? {} : module_data;
	const term = seed.term || {};
	const parent = document.querySelector('#term-form-app').parentNode;

	const options = {
		data() {
			return {
				term: term,
				taxonomyLabel: seed.taxonomy_label || term.taxonomy || '',
				hierarchical: !!seed.hierarchical,
				i18n: seed.i18n || {},
				form: {
					name: term.name || '',
					slug: term.slug || '',
					parent: Number(term.parent || 0),
					description: term.description || '',
				},
				parentOptions: [],
				optionsLoading: false,
				busy: false,
				error: '',
			};
		},
		async mounted() {
			if (!this.hierarchical) {
				return;
			}
			this.optionsLoading = true;
			try {
				const res = await wkr_query('admin/term-options', {
					taxonomy: this.term.taxonomy,
					exclude_tree: this.term.term_id,
				});
				this.parentOptions = (res && res.options) || [];
			} catch (e) {
				this.error = wkr_format_api_error(e);
			} finally {
				this.optionsLoading = false;
			}
		},
		methods: {
			async submit() {
				if (this.busy) {
					return;
				}
				this.busy = true;
				this.error = '';
				try {
					await wkr_action('admin/update-term', {
						term: {
							term_taxonomy_id: this.term.term_taxonomy_id,
							taxonomy: this.term.taxonomy,
							name: this.form.name.trim(),
							slug: this.form.slug.trim(),
							parent: this.hierarchical ? Number(this.form.parent || 0) : 0,
							description: this.form.description.trim(),
						},
					});
					window.dispatchEvent(new CustomEvent('wkr:term-updated', {
						detail: { term_taxonomy_id: this.term.term_taxonomy_id },
					}));
					wkr_reset_modal();
				} catch (e) {
					this.error = wkr_format_api_error(e);
					this.busy = false;
				}
			},
			close() {
				wkr_reset_modal();
			},
		},
		updated() {
			wkr_transition_height(parent, wkr_transition_time);
		},
	};

	wkr_mount_vue('#term-form-app', options);
}
</script>
