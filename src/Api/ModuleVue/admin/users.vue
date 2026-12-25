<style>
	#vue-users-app .user-card { border-left: 3px solid #dbdbdb; }
	#vue-users-app .user-card.is-banned { border-left-color: #f14668; }
	#vue-users-app .user-card.is-active { border-left-color: #48c78e; }
	#vue-users-app .media-title { word-break: break-word; overflow-wrap: break-word; }
</style>
<div id="vue-users-app" v-cloak>
	<div class="wnd-filter-tabs mb-3">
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
			<div class="column is-narrow">{{ tab.label }}</div>
			<div class="column tabs">
				<ul class="tab is-size-7">
					<li v-for="(value, key) in tab.options" :key="key" :class="is_active(tab.key, value)">
						<a @click="update_filter(tab.key, value)">{{ key }}</a>
					</li>
				</ul>
			</div>
		</div>
	</div>
	<div id="users-list" class="mb-4">
		<div v-for="item in data.items" :key="item.ID" class="box user-card item p-3" :class="statusItemClass(item.status)">
			<!-- 第一行：用户 + 注册时间 -->
			<div class="is-flex is-justify-content-space-between is-align-items-center pb-2" style="border-bottom:1px solid #EEE;">
				<div class="is-flex is-align-items-center" style="min-width:0;">
					<div style="min-width:0;">
						<a class="has-text-weight-semibold media-title" @click="show_info(item.ID)">{{ item.display_name || item.user_login }}</a>
						<div class="is-size-7 has-text-grey mt-1 is-flex is-flex-wrap-wrap">
							<span class="mr-3"><i class="fas fa-hashtag mr-1"></i>{{ item.ID }}</span>
							<span class="mr-3"><i class="fas fa-calendar-alt mr-1"></i><time>{{ item.user_registered }}</time></span>
							<span v-for="role in item.roles" :key="role" class="tag is-light mr-1 mb-0">{{ role }}</span>
						</div>
					</div>
				</div>
				<span class="tag ml-2" :class="statusClass(item.status)">{{ statusLabel(item.status) }}</span>
			</div>
			<!-- 第二行：统计 -->
			<div class="is-size-7 has-text-grey mt-2 is-flex is-flex-wrap-wrap">
				<span class="mr-3"><i class="fas fa-wallet mr-1"></i>{{ formatBalance(item.wnd_user.balance) }}</span>
				<span class="mr-3"><i class="fas fa-clock mr-1"></i>{{ formatTime(item.wnd_user.last_login) }}</span>
				<span class="mr-3"><i class="fas fa-sign-in-alt mr-1"></i>{{ formatCount(item.wnd_user.login_count) }} {{ i18n.logins }}</span>
				<span><i class="fas fa-network-wired mr-1"></i>{{ formatIP(item.wnd_user.client_ip) }}</span>
			</div>
			<!-- 第三行：操作 -->
			<div class="mt-2 is-flex is-justify-content-flex-end">
				<div class="tags mb-0">
					<span class="tag is-light is-clickable mr-1 mb-0" :class="`is-${wkr.color.second}`" @click="show_info(item.ID)">
						<i class="fas fa-info-circle mr-1"></i>{{ i18n.info }}
					</span>
					<span class="tag is-light is-clickable mr-1 mb-0" :class="`is-${wkr.color.second}`" @click="ajax_modal('admin/user-status-form', { user_id: item.ID })">
						<i class="fas fa-cog mr-1"></i>{{ i18n.status }}
					</span>
					<span class="tag is-danger is-light is-clickable mb-0" @click="confirm_delete(item)">
						<i class="fas fa-trash-alt mr-1"></i>{{ i18n.delete }}
					</span>
				</div>
			</div>
		</div>
		<div v-if="!data.items.length && !loading" class="has-text-centered has-text-grey py-6">
			<i class="fas fa-inbox fa-2x mb-3"></i>
			<p>{{ i18n.noUsers }}</p>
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
				tabs: module_data.tabs || [],
				i18n: module_data.i18n || {},
				loading: false,
			};

			return { ...super.data(), ...data };
		}

		// 弹窗表单提交成功后广播 wkr:user-updated，列表原地刷新（不换 hash、不重挂模块）。
		mounted() {
			super.mounted();
			window.addEventListener('wkr:user-updated', this.refresh_after_update);
		}
		beforeUnmount() {
			window.removeEventListener('wkr:user-updated', this.refresh_after_update);
			super.beforeUnmount();
		}
		refresh_after_update() {
			this.query();
		}

		async query() {
			this.loading = true;
			try {
				const res = await wkr_query('admin/users', this.param);
				this.data = res || { items: [] };
			} finally {
				this.loading = false;
			}
		}

		async show_info(userId) {
			try {
				const res = await wkr_query('user/profile', { id: userId });
				let html = '<table class="table is-bordered is-striped is-fullwidth"><tbody>';
				for (const key in res) {
					if (!Object.prototype.hasOwnProperty.call(res, key)) continue;
					if (key === 'avatar_url') continue;
					html += `<tr><th>${wkr_escape_html(key)}</th><td>${wkr_escape_html(String(res[key]))}</td></tr>`;
				}
				html += '</tbody></table>';
				wkr_alert_modal(html);
			} catch (e) {
				wkr_alert_modal('<div class="notification is-danger is-light">' + wkr_escape_html(e.message || String(e)) + '</div>', false);
			}
		}

		ajax_modal(modulePath, params) {
			wkr_ajax_modal(modulePath, params);
		}

		async confirm_delete(item) {
			const label = item.display_name || item.user_login || ('#' + item.ID);
			if (!window.confirm(label + ' — ' + (this.i18n.delete || 'Delete') + '?')) {
				return;
			}
			try {
				await wkr_action('admin/delete-user', { user: { ID: item.ID } });
				this.query();
			} catch (e) {
				wkr_alert_modal('<div class="notification is-danger is-light">' + wkr_escape_html(e.message || String(e)) + '</div>', false);
			}
		}

		statusItemClass(status) {
			return status === 'banned' ? 'is-banned' : 'is-active';
		}
		statusClass(status) {
			return status === 'banned' ? 'is-danger' : 'is-success';
		}
		statusLabel(status) {
			return status === 'banned' ? this.i18n.banned : this.i18n.active;
		}
		formatTime(val) {
			if (!val || Number(val) === 0) return this.i18n.never;
			return this.timeToString(Number(val));
		}
		formatCount(val) {
			return val === 0 ? 0 : (val || 0);
		}
		formatIP(val) {
			return val || this.i18n.notAvailable;
		}
		formatBalance(val) {
			return (val === 0 || val === undefined || val === null || val === '') ? '0.00' : val;
		}
	}

	const container = '#vue-users-app';
	const custom = new App_Filter(container);
	const vueComponent = custom.toVueComponent();

	wkr_mount_vue(container, vueComponent);
}
</script>
