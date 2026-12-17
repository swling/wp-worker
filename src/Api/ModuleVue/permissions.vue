<div id="permissions-app" v-cloak>
	<div v-if="loading" class="notice">{{ i18n.loading }}</div>
	<div v-else-if="error" class="notification is-danger is-light">{{ error }}</div>
	<template v-else>
		<div class="box">
			<p class="heading"><i class="fa-solid fa-user" aria-hidden="true"></i> {{ i18n.currentUser }}</p>
			<table class="table is-fullwidth">
				<tbody>
					<tr><th>{{ i18n.loggedIn }}</th><td>{{ session.logged_in }}</td></tr>
					<tr><th>{{ i18n.userId }}</th><td>{{ session.user ? session.user.id : '-' }}</td></tr>
					<tr><th>{{ i18n.roles }}</th><td>{{ roleText }}</td></tr>
				</tbody>
			</table>
		</div>
		<div class="box">
			<p class="heading"><i class="fa-solid fa-key" aria-hidden="true"></i> {{ i18n.capabilities }}</p>
			<div class="tags">
				<span class="tag is-info" v-for="capability in session.capabilities" :key="capability">{{ capability }}</span>
			</div>
			<p v-if="!session.capabilities.length" class="has-text-grey">{{ i18n.noCapabilities }}</p>
		</div>
		<button class="button is-small" type="button" @click="loadSession">{{ i18n.refresh }}</button>
	</template>
</div>
<script>
{
	// 与插件 Wnd_Module_Vue 同形：module_data 由后端 build 前置的内联 <script> 注入。
	// 本模块不自带业务数据，登录态 / 角色 / 能力全部复用 GET /api/query/auth/session；
	// 收尾用 wkr_mount_vue，容器被覆盖、旧节点摘除时自动卸载，防反复切换泄漏旧实例。
	const seed = typeof module_data === 'undefined' ? {} : module_data;
	const parent = document.querySelector('#permissions-app').parentNode;

	const options = {
		data() {
			return {
				i18n: seed.i18n || {},
				session: { logged_in: false, user: null, capabilities: [] },
				loading: true,
				error: '',
			};
		},
		computed: {
			roleText() {
				const user = this.session.user;

				return user && Array.isArray( user.roles ) ? user.roles.join( ', ' ) : '-';
			},
		},
		methods: {
			// 经 wkr_query 封装（自动拼 /api/query 基址、GET）；throw 模型：成功返回 data，失败抛错。
			async loadSession() {
				this.loading = true;
				this.error   = '';

				try {
					const data = await wkr_query( 'auth/session' );

					this.session = data || this.session;
				} catch ( error ) {
					this.error = error.message || String( error );
				} finally {
					this.loading = false;
				}
			},
		},
		mounted() {
			this.loadSession();
		},
		updated() {
			wkr_transition_height( parent, wkr_transition_time );
		},
	};

	wkr_mount_vue( '#permissions-app', options );
}
</script>
