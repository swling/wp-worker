<style>
	.attachment-card.is-selected {
		border-left: 3px solid #3273dc;
	}
	.attachment-thumb {
		object-fit: cover;
	}
</style>
<div id="vue-attachments-app" v-cloak>
	<div class="wnd-filter-tabs mb-3">
		<div v-for="tab in tabs" :key="tab.key" class="columns is-marginless is-vcentered is-mobile is-size-7">
			<div class="column is-narrow">{{tab.label}}</div>
			<div class="column tabs">
				<ul class="tab is-size-7">
					<li v-for="(value, key) in tab.options" :key="key" :class="is_active(tab.key, value)">
						<a @click="update_filter(tab.key, value)">{{key}}</a>
					</li>
				</ul>
			</div>
		</div>
	</div>

	<div class="level is-mobile mb-3" v-if="data.results.length">
		<div class="level-left">
			<label class="checkbox is-size-7">
				<input type="checkbox" v-model="allSelected"> {{i18n.select_page}}
			</label>
			<span class="ml-3 is-size-7 has-text-grey" v-if="selectedItems.length">{{fmt('selected', selectedItems.length)}}</span>
		</div>
		<div class="level-right">
			<button class="button is-small is-danger is-light" :disabled="!selectedItems.length || deleting" @click="delete_selected">
				<i class="fas fa-trash-alt mr-1"></i>{{i18n.delete_selected}}
			</button>
		</div>
	</div>

	<div id="lists" class="mb-4">
		<div v-for="(item, index) in data.results" :key="item.ID" class="box p-3 attachment-card" :class="{'is-selected': item.selected}">
			<div class="is-flex is-align-items-center">
				<label class="checkbox mr-2">
					<input type="checkbox" v-model="item.selected">
				</label>

				<div v-if="is_image(item) && item.url" class="mr-3" style="flex-shrink:0;">
					<p class="image is-48x48">
						<img class="attachment-thumb" :src="item.url" :alt="file_name(item)" style="width:48px;height:48px;">
					</p>
				</div>
				<div v-else class="mr-3 has-background-light has-text-grey is-flex is-align-items-center is-justify-content-center" style="width:48px;height:48px;flex-shrink:0;">
					<i class="fa-2x" :class="file_icon(item)"></i>
				</div>

				<div style="min-width:0;flex:1;">
					<div style="word-break:break-all;">
						<a v-if="item.url" :href="item.url" target="_blank" rel="noopener noreferrer">{{file_name(item)}}</a>
						<span v-else>{{file_name(item)}}</span>
					</div>
					<div class="is-size-7 has-text-grey mt-1 is-flex is-flex-wrap-wrap">
						<span class="tag is-light is-small mr-1 mb-1">{{item.mime_type || '-'}}</span>
						<span class="mr-3 mb-1"><i class="fas fa-clock mr-1"></i>{{timeToString(item.created_at)}}</span>
						<span v-if="is_manager" class="mr-3 mb-1"><i class="fas fa-user mr-1"></i>{{item.user_id || '-'}}</span>
						<span v-if="item.post_id" class="mr-3 mb-1"><i class="fas fa-file-alt mr-1"></i>{{item.post_id}}</span>
						<span class="mb-1"><i class="fas fa-hashtag mr-1"></i>{{item.ID}}</span>
					</div>
				</div>

				<button class="button is-small is-danger is-light ml-2" :disabled="deleting" @click="delete_attachment(item.ID, index)">
					<i class="fas fa-trash-alt"></i>
				</button>
			</div>
		</div>

		<div v-if="!data.results.length" class="notification is-light has-text-centered">
			<i class="fas fa-folder-open mr-2"></i>{{i18n.empty}}
		</div>
	</div>

	<wkr-pagination :paged="param.paged" :number="data.number" :per-page="param.number" @turn="update_filter('paged', $event)"></wkr-pagination>
</div>
<script>
{
	class App_Filter extends Filter {
		data() {
			const data = {
				data: { results: [], number: 0 },
				tabs: module_data.tabs || [],
				i18n: module_data.i18n || {},
				is_manager: module_data.is_manager || false,
				deleting: false,
			};

			const base = super.data();
			return { ...base, ...data };
		}

		fmt(key, ...args) {
			let index = 0;
			return String(this.i18n[key] || key).replace(/%[ds]/g, () => args[index++]);
		}

		computed() {
			return {
				allSelected: {
					get() {
						return this.data.results.length > 0 && this.data.results.every(item => item.selected);
					},
					set(value) {
						this.data.results.forEach(item => { item.selected = value; });
					}
				},
				selectedItems() {
					return this.data.results.filter(item => item.selected).map(item => item.ID);
				}
			};
		}

		async query() {
			const res = await wkr_query('attachments', this.param);
			this.data = res || { results: [], number: 0 };
		}

		// 文件名：取相对路径末段
		file_name(item) {
			return (item.file_path || '').split('/').pop() || ('#' + item.ID);
		}

		is_image(item) {
			return (item.mime_type || '').startsWith('image/');
		}

		file_icon(item) {
			const mime = item.mime_type || '';
			if (mime.startsWith('video/')) return 'fas fa-file-video';
			if (mime.startsWith('audio/')) return 'fas fa-file-audio';
			if (mime.includes('pdf')) return 'fas fa-file-pdf';
			if (mime.includes('zip') || mime.includes('compressed') || mime.includes('rar') || mime.includes('tar')) return 'fas fa-file-archive';
			if (mime.startsWith('text/')) return 'fas fa-file-alt';
			return 'fas fa-file';
		}

		async delete_attachment(id, index) {
			if (!confirm(this.fmt('confirm_delete'))) {
				return;
			}
			this.deleting = true;
			try {
				await wkr_action('attachment/delete', { file_id: id });
				this.data.results.splice(index, 1);
				this.data.number = this.data.results.length;
				if (!this.data.results.length && this.param.paged > 1) {
					this.update_filter('paged', +this.param.paged - 1);
				}
			} catch (error) {
				window.alert(error.message || this.i18n.delete_failed);
			} finally {
				this.deleting = false;
			}
		}

		async delete_selected() {
			const ids = this.selectedItems;
			if (!ids.length) {
				return;
			}
			if (!confirm(this.fmt('confirm_delete_selected', ids.length))) {
				return;
			}
			this.deleting = true;
			let failed = 0;
			try {
				for (const id of ids) {
					try {
						await wkr_action('attachment/delete', { file_id: id });
					} catch (error) {
						failed++;
					}
				}
				await this.query();
				if (failed) {
					window.alert(this.fmt('delete_failed', failed));
				}
			} finally {
				this.deleting = false;
			}
		}
	}

	const container = "#vue-attachments-app";
	const attachmentApp = new App_Filter(container);
	const vueComponent = attachmentApp.toVueComponent();

	wkr_mount_vue(container, vueComponent);
}
</script>
