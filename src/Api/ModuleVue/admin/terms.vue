<style>
	#vue-terms-app .term-name { display: inline-block; word-break: break-word; overflow-wrap: break-word; }
	#vue-terms-app .term-description { max-width: 24rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
	#vue-terms-app .taxonomy-tabs { gap: 0.35rem; flex-wrap: wrap; }
	#vue-terms-app .taxonomy-tab { border-radius: 4px; }
	#vue-terms-app .table td,
	#vue-terms-app .table th { line-height: 2rem; }
</style>
<div id="vue-terms-app" v-cloak>
	<div class="mb-4">
		<div class="buttons taxonomy-tabs mb-3">
			<button v-for="tax in taxonomies" :key="tax.name" type="button" class="button taxonomy-tab"
				:class="tax.name === currentTaxonomy ? `is-${wkr.color.primary}` : 'is-light'"
				@click="switchTaxonomy(tax.name)">{{ tax.label }}</button>
		</div>
		<div class="field has-addons">
			<div class="control is-expanded">
				<input class="input is-small" type="text" v-model.lazy="param.search" :placeholder="i18n.search" @keyup.enter="query()">
			</div>
			<div class="control">
				<button class="button is-small" :class="`is-${wkr.color.second}`" type="button" @click="query()">
					<span class="icon"><i class="fas fa-search"></i></span>
				</button>
			</div>
		</div>
	</div>

	<div v-if="error" class="notification is-danger is-light">
		<button class="delete" type="button" :aria-label="i18n.cancel" @click="error = ''"></button>
		{{ error }}
	</div>

	<div class="columns is-variable is-4">
		<div class="column is-one-third">
			<div class="box p-4">
				<h2 class="title is-6 mb-4">{{ i18n.addTerm }}: {{ currentLabel }}</h2>
				<form @submit.prevent="submitNew">
					<div class="field">
						<label class="label">{{ i18n.name }}</label>
						<div class="control">
							<input class="input" type="text" v-model="form.name" required>
						</div>
					</div>
					<div class="field">
						<label class="label">{{ i18n.slug }}</label>
						<div class="control">
							<input class="input" type="text" v-model="form.slug">
						</div>
					</div>
					<div class="field" v-if="isHierarchical">
						<label class="label">{{ i18n.parent }}</label>
						<div class="control">
							<div class="select is-fullwidth">
								<select v-model.number="form.parent">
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
					<div class="field">
						<div class="control">
							<button class="button" type="submit" :disabled="busy"
								:class="[ `is-${wkr.color.primary}`, { 'is-loading': busy } ]">
								{{ busy ? i18n.saving : i18n.save }}
							</button>
						</div>
					</div>
				</form>
			</div>
		</div>
		<div class="column">
			<div class="box p-0" style="overflow-x: auto;">
				<table class="table is-striped is-fullwidth mb-0">
					<thead>
						<tr>
							<th>{{ i18n.name }}</th>
							<th>{{ i18n.slug }}</th>
							<th>{{ i18n.description }}</th>
							<th class="has-text-right">{{ i18n.count }}</th>
							<th class="has-text-right">#</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="item in data.items" :key="item.term_taxonomy_id">
							<td>
								<span class="term-name" :style="{ paddingLeft: (item.depth * 1.25) + 'rem' }">{{ termLabel(item) }}</span>
							</td>
							<td>{{ item.slug }}</td>
							<td class="term-description">{{ item.description }}</td>
							<td class="has-text-right">{{ item.count }}</td>
							<td class="has-text-right">
								<div class="tags is-inline-flex mb-0">
									<span class="tag is-light is-clickable mb-0" :class="`is-${wkr.color.second}`" @click="editTerm(item)">
										<i class="fas fa-pen mr-1"></i>{{ i18n.edit }}
									</span>
									<span class="tag is-danger is-light is-clickable mb-0" @click="confirmDelete(item)">
										<i class="fas fa-trash-alt mr-1"></i>{{ i18n.delete }}
									</span>
								</div>
							</td>
						</tr>
						<tr v-if="!data.items.length && !loading">
							<td colspan="5" class="has-text-centered has-text-grey py-6">{{ i18n.noTerms }}</td>
						</tr>
					</tbody>
				</table>
			</div>
			<wkr-pagination :paged="param.paged" :number="data.items.length" :per-page="param.number"
				@turn="update_filter('paged', $event)"></wkr-pagination>
		</div>
	</div>
</div>
<script>
{
	class App_Filter extends Filter {
		data() {
			const data = {
				data: { items: [] },
				taxonomies: module_data.taxonomies || [],
				defaultTaxonomy: module_data.taxonomy || '',
				i18n: module_data.i18n || {},
				form: { name: '', slug: '', parent: 0, description: '' },
				parentOptions: [],
				optionsTaxonomy: '',
				optionsDirty: false,
				busy: false,
				error: '',
				loading: false,
				requestId: 0,
			};

			return { ...super.data(), ...data };
		}

		computed() {
			return {
				currentTaxonomy() {
					return this.param.taxonomy || this.defaultTaxonomy;
				},
				currentTaxonomyInfo() {
					return this.taxonomies.find((tax) => tax.name === this.currentTaxonomy) || {};
				},
				currentLabel() {
					return this.currentTaxonomyInfo.label || this.currentTaxonomy;
				},
				isHierarchical() {
					return !!this.currentTaxonomyInfo.hierarchical;
				},
			};
		}

		mounted() {
			super.mounted();
			window.addEventListener('wkr:term-updated', this.refreshAfterUpdate);
		}
		beforeUnmount() {
			window.removeEventListener('wkr:term-updated', this.refreshAfterUpdate);
			super.beforeUnmount();
		}
		refreshAfterUpdate() {
			this.optionsDirty = true;
			this.query();
		}
		termLabel(item) {
			return item.depth > 0 ? '— ' + item.name : item.name;
		}

		// requestId 防串：并发只让最后一次回包写入列表、下拉与加载状态。
		async query() {
			const queryId = ++this.requestId;
			this.loading = true;
			this.error = '';
			try {
				const optionsPromise = this.loadParentOptions(this.currentTaxonomy, queryId);
				const res = await wkr_query('admin/terms', this.param);
				await optionsPromise;
				if (queryId !== this.requestId) {
					return;
				}
				this.data = res || { items: [] };
				if (!this.isHierarchical) {
					this.form.parent = 0;
				}
			} catch (e) {
				if (queryId === this.requestId) {
					this.error = wkr_format_api_error(e);
				}
			} finally {
				if (queryId === this.requestId) {
					this.loading = false;
				}
			}
		}

		async loadParentOptions(taxonomy, queryId) {
			if (this.optionsTaxonomy === taxonomy && !this.optionsDirty) {
				return;
			}
			try {
				const res = await wkr_query('admin/term-options', { taxonomy: taxonomy });
				if (queryId !== this.requestId || taxonomy !== this.currentTaxonomy) {
					return;
				}
				this.parentOptions = (res && res.options) || [];
				this.optionsTaxonomy = taxonomy;
				this.optionsDirty = false;
			} catch (e) {
				if (queryId === this.requestId) {
					this.error = wkr_format_api_error(e);
				}
			}
		}

		switchTaxonomy(taxonomy) {
			this.optionsDirty = true;
			this.form.parent = 0;
			this.update_filter('taxonomy', taxonomy, ['search']);
		}

		async submitNew() {
			if (this.busy) {
				return;
			}
			this.error = '';
			if (!this.form.name.trim()) {
				this.error = this.i18n.requiredFields || 'Please fill in all required fields';
				return;
			}
			this.busy = true;
			try {
				await wkr_action('admin/insert-term', {
					term: {
						taxonomy: this.currentTaxonomy,
						name: this.form.name.trim(),
						slug: this.form.slug.trim(),
						parent: this.isHierarchical ? Number(this.form.parent || 0) : 0,
						description: this.form.description.trim(),
					},
				});
				this.form = { name: '', slug: '', parent: 0, description: '' };
				this.optionsDirty = true;
				await this.query();
			} catch (e) {
				this.error = wkr_format_api_error(e);
			} finally {
				this.busy = false;
			}
		}

		editTerm(item) {
			wkr_ajax_modal('admin/term-form', {
				term_taxonomy_id: item.term_taxonomy_id,
				taxonomy: this.currentTaxonomy,
			});
		}

		async confirmDelete(item) {
			const message = this.isHierarchical ? this.i18n.deleteConfirmTree : this.i18n.deleteConfirm;
			if (!window.confirm(message)) {
				return;
			}
			this.error = '';
			try {
				await wkr_action('admin/delete-term', { term: { term_taxonomy_id: item.term_taxonomy_id } });
				this.optionsDirty = true;
				await this.query();
			} catch (e) {
				this.error = wkr_format_api_error(e);
			}
		}
	}

	const container = '#vue-terms-app';
	const custom = new App_Filter(container);
	const vueComponent = custom.toVueComponent();

	wkr_mount_vue(container, vueComponent);
}
</script>
