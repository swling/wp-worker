<style>
	/* 左边框按状态着色，参考 radio-hub：状态是列表的主视觉线索 */
	.post-card.item {
		border-left: 3px solid #dbdbdb;
	}
	.post-card.item.status-publish {
		border-left-color: #48c78e;
	}
	.post-card.item.status-draft {
		border-left-color: #7a7a7a;
	}
	.post-card.item.status-pending {
		border-left-color: #f14668;
	}
	.post-card.item.status-private {
		border-left-color: #3273dc;
	}
	.post-card.item.status-trash {
		border-left-color: #ffe08a;
	}
	.post-card .media-title {
		word-break: break-word;
		overflow-wrap: break-word;
	}
	.post-thumb {
		object-fit: cover;
	}
	/* 日期高亮保留：从边框移到时间文字，避免与状态色冲突 */
	.post-card.is-today time {
		color: #f14668;
	}
	.post-card.is-yesterday time {
		color: #48c78e;
	}
</style>
<div id="vue-posts-app" v-cloak>
	<div class="wnd-filter-tabs mb-3">
		<div class="is-flex is-justify-content-flex-end mb-2">
			<span class="tag is-light is-clickable mb-0" :class="`is-${wkr.color.primary}`" @click="open_post_form(0)">
				<i class="fa-solid fa-plus mr-1"></i>{{ i18n.new }}
			</span>
		</div>
		<!-- 搜索 -->
		<div class="field has-addons has-addons-right mb-2">
			<div class="control is-expanded">
				<input class="input is-small" type="text" v-model.lazy="param.search" :placeholder="i18n.search" @keyup.enter="query()">
			</div>
			<div class="control">
				<button class="button is-small" :class="`is-${wkr.color.second}`" @click="query()">
					<span class="icon"><i class="fas fa-search"></i></span>
				</button>
			</div>
		</div>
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
	<div id="posts-list" class="mb-4">
		<div v-for="(item, index) in data.items" :key="item.ID" class="box post-card item p-3" :class="[statusItemClass(item.post_status), getItemClass(item)]">
			<!-- 标题行：缩略图 + 状态 + 标题，右上角为内容类型 -->
			<div class="is-flex is-justify-content-space-between is-align-items-start pb-2" style="border-bottom:1px solid #EEE;">
				<div class="is-flex" style="min-width:0;">
					<div v-if="item.thumbnail" class="mr-3" style="flex-shrink:0;">
						<p class="image is-48x48">
							<img class="post-thumb" :src="item.thumbnail" :alt="item.post_title" style="width:48px;height:48px;">
						</p>
					</div>
					<div v-else class="mr-3 has-background-light has-text-grey is-flex is-align-items-center is-justify-content-center" style="width:48px;height:48px;flex-shrink:0;">
						<i class="fas fa-image"></i>
					</div>
					<div style="min-width:0;">
						<div class="is-flex is-align-items-center is-flex-wrap-wrap">
							<span class="tag is-light mr-2" :class="statusClass(item.post_status)">{{ item.post_status }}</span>
							<a :href="item.link" target="_blank" rel="noopener" class="has-text-weight-semibold media-title">{{ item.post_title }}</a>
						</div>
						<!-- 元信息聚合一行：ID / 作者 / 日期 / 浏览量，图标化 -->
						<div class="is-size-7 has-text-grey mt-1 is-flex is-flex-wrap-wrap">
							<span class="mr-3"><i class="fas fa-hashtag mr-1"></i>{{ item.ID }}</span>
							<span class="mr-3"><i class="fas fa-user mr-1"></i>{{ item.post_author }}</span>
							<span class="mr-3"><i class="fas fa-calendar-alt mr-1"></i><time>{{ item.post_date }}</time></span>
							<span><i class="fas fa-eye mr-1"></i>{{ formatViews(item.total_views ?? 0) }}</span>
						</div>
					</div>
				</div>
				<span class="tag is-light ml-2">{{ postTypeLabel(item.post_type) }}</span>
			</div>
			<!-- term 分组标签：按 taxonomy 分组，组内名称点号分隔 -->
			<div v-if="termGroups(item.terms).length" class="mt-2 is-flex is-flex-wrap-wrap">
				<span v-for="group in termGroups(item.terms)" :key="group.key" class="tag is-light mr-1 mb-1" :class="group.color">
					<i :class="group.icon" class="mr-1"></i>
					<span v-for="(name, index) in group.parts" :key="index"><span v-if="index">&nbsp;·&nbsp;</span>{{ name }}</span>
				</span>
			</div>
			<!-- 右下角操作按钮：Edit 整页切到 post-form，Quick Edit 在同一 post-form 模块经弹窗加载，Status 弹窗改状态，Info 仍待落地。 -->
			<div class="mt-1 is-flex is-justify-content-flex-end">
				<div class="tags mb-0">
					<span class="tag is-light is-clickable mr-1 mb-0" :class="`is-${wkr.color.second}`" @click="open_post_form(item.ID)">
						<i class="fa-solid fa-pen-to-square"></i>{{ i18n.edit }}
					</span>
					<span class="tag is-light is-clickable mr-1 mb-0" :class="`is-${wkr.color.second}`" @click="ajax_modal('post/post-form', { post_id: item.ID })">
						<i class="fas fa-bolt mr-1"></i>{{ i18n.quickEdit }}
					</span>
					<span class="tag is-light is-clickable mr-1 mb-0" :class="`is-${wkr.color.second}`" @click="ajax_modal('post/post-status-form', { post_id: item.ID })">
						<i class="fas fa-cog mr-1"></i>{{ i18n.status }}
					</span>
					<a class="tag is-light is-small mr-1 mb-0" :class="`is-${wkr.color.second}`" @click="ajax_modal('post/wnd_post_detail', { post_id: item.ID })">
						<i class="fas fa-info-circle mr-1"></i>{{ i18n.info }}
					</a>
				</div>
			</div>
		</div>
		<div v-if="!data.items.length && !loading" class="has-text-centered has-text-grey py-6">
			<i class="fas fa-inbox fa-2x mb-3"></i>
			<p>{{ i18n.noPosts }}</p>
		</div>
	</div>
	<wkr-pagination :paged="param.paged" :number="data.items.length" :per-page="param.number" @turn="update_filter('paged', $event)"></wkr-pagination>
</div>
<script>
{
	// 照搬插件 posts.vue 的 App_Filter：继承 Filter 基类，只换查询入口。
	class App_Filter extends Filter {
		data() {
			const data = {
				data: { items: [] },
				tabs: module_data.tabs,
				postTypes: module_data.postTypes || {},
				i18n: module_data.i18n || {},
				loading: false,
			};

			const base = super.data();
			return { ...base, ...data };
		}

		// 状态表单弹窗提交成功后广播 wkr:post-status-changed，列表原地刷新（不换 hash、不重挂模块）。
		mounted() {
			super.mounted();
			window.addEventListener('wkr:post-status-changed', this.refresh_after_status);
		}
		beforeUnmount() {
			window.removeEventListener('wkr:post-status-changed', this.refresh_after_status);
			super.beforeUnmount();
		}
		refresh_after_status() {
			this.query();
		}

		// 查询：插件 wnd_query('wnd_posts', param, {Container}) → 本项目 wkr_query('posts', param)。
		// 返回 items / has_more / page / per_page；items 每行已带 meta / terms / thumbnail / link / total_views。
		async query() {
			// 列表不展示正文：omit_content 让查询层连 post_content 都不读，比事后 unset 更省。
			// 作为固定查询选项传入，不进 param 初值，避免被 update_filter 写进 hash。
			const params = { ...this.param, omit_content: true };
			this.loading = true;
			try {
				const res = await wkr_query('posts', params);
				this.data = res || { items: [] };
			} finally {
				this.loading = false;
			}
		}
		// 打开 post-form 模块：换 module 段让外壳重新 embed，post_id 随 hash 一起传入；
		// 列表筛选参数清掉，避免残留到表单模块。Status 走弹窗模块，不换 hash。
		open_post_form(postId) {
			wkr_update_url_hash(
				{ module: 'post/post-form', post_id: postId > 0 ? postId : null },
				[ 'status', 'post_type', 'paged', 'orderby', 'search', 'context', 'number' ]
			);
		}
		ajax_modal(module, params) {
			wkr_ajax_modal(module, params);
		}
		// 日期高亮：今天 / 昨天，作用在时间文字上（左边框让给状态色）。
		getItemClass(item) {
			const date = new Date(item.post_date);
			const now = new Date();

			const isSameDate = (d1, d2) =>
				d1.getFullYear() === d2.getFullYear() &&
				d1.getMonth() === d2.getMonth() &&
				d1.getDate() === d2.getDate();

			const yesterday = new Date();
			yesterday.setDate(now.getDate() - 1);

			if (isSameDate(date, now)) {
				return 'is-today';
			} else if (isSameDate(date, yesterday)) {
				return 'is-yesterday';
			} else {
				return '';
			}
		}
		// 左边框状态色：状态名映射到 status-* class，配色见顶部 style。
		statusItemClass(status) {
			return 'status-' + (status || 'default');
		}
		// 内容类型展示名：取 module_data.postTypes 的已翻译标签，未声明类型（如 revision）回退原名。
		postTypeLabel(postType) {
			return this.postTypes[postType] || postType || '';
		}
		// 状态标签配色
		statusClass(status) {
			return {
				'is-success': status === 'publish',
				'is-warning': status === 'draft',
				'is-danger': status === 'trash',
				'is-info': status === 'pending',
				'is-light': !status
			};
		}
		// 浏览量格式化：万 / 千缩写，参考 radio-hub 的 W / K 口径。
		formatViews(views) {
			const n = Number(views) || 0;
			if (n >= 10000) return (n / 10000).toFixed(2) + 'W';
			if (n >= 1000) return (n / 1000).toFixed(2) + 'K';
			return String(n);
		}
		// 是否有 terms
		hasTerms(terms) {
			if (!terms) return false;
			return Object.keys(terms).some(
				key => Array.isArray(terms[key]) && terms[key].length
			);
		}
		// 扁平化 taxonomy（保留，供其他模板复用）
		flatTerms(terms) {
			if (!terms) return [];
			let result = [];
			Object.keys(terms).forEach(tax => {
				if (Array.isArray(terms[tax])) {
					terms[tax].forEach(t => {
						if (t && t.name) {
							result.push({ ...t, tax });
						}
					});
				}
			});
			return result;
		}
		// taxonomy 颜色
		termClass(tax) {
			return {
				'is-info': tax === 'category',
				'is-warning': tax === 'post_tag'
			};
		}
		// 按 taxonomy 分组，组内名称点号分隔：参考 radio-hub 的 term 分组，不引入流媒体 taxonomy。
		termGroups(terms) {
			if (!terms) return [];
			const icons = { category: 'fas fa-folder', post_tag: 'fas fa-tag' };
			const groups = [];
			Object.keys(terms).forEach(tax => {
				if (!Array.isArray(terms[tax])) return;
				const parts = terms[tax].filter(t => t && t.name).map(t => t.name);
				if (parts.length) {
					groups.push({ key: tax, icon: icons[tax] || 'fas fa-tag', color: this.termClass(tax), parts });
				}
			});
			return groups;
		}
	}

	const el = "#vue-posts-app";
	const custom = new App_Filter(el);
	const vueComponent = custom.toVueComponent();

	wkr_mount_vue(el, vueComponent);
}
</script>
