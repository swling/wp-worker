<style>
	#admin-overview-app .site-grid {
		display: grid;
		grid-template-columns: repeat(3, minmax(0, 1fr));
		gap: .5rem 1rem;
	}
</style>
<div id="admin-overview-app" v-cloak>
	<div v-if="loading" class="notice">{{ i18n.loading }}</div>
	<div v-else-if="error" class="notification is-danger is-light">{{ error }}</div>
	<template v-else>
		<div class="columns is-multiline">
			<div class="column is-12">
				<div class="box">
					<p class="heading"><i class="fa-solid fa-server" aria-hidden="true"></i> {{ i18n.site }}</p>
					<div class="site-grid">
						<div><span class="has-text-grey">{{ i18n.host }}</span><p>{{ site.host || '-' }}</p></div>
						<div><span class="has-text-grey">{{ i18n.theme }}</span><p>{{ site.theme || '-' }}</p></div>
						<div><span class="has-text-grey">PHP</span><p>{{ site.php || '-' }}</p></div>
					</div>
				</div>
			</div>
			<div class="column is-6">
				<div class="box">
					<p class="heading">
						<i class="fa-solid fa-heart-pulse" aria-hidden="true"></i> {{ i18n.health }}
						<span class="tag" :class="statusClass">{{ health.status }}</span>
					</p>
					<table class="table is-fullwidth">
						<tbody>
							<tr><th>{{ i18n.database }}</th><td :class="statusClassOf( health.checks.db )">{{ health.checks.db }}</td></tr>
							<tr><th>{{ i18n.cache }}</th><td :class="statusClassOf( health.checks.redis )">{{ health.checks.redis }}</td></tr>
							<tr><th>{{ i18n.status }}</th><td :class="statusClassOf( health.status )">{{ health.status }}</td></tr>
							<tr><th>{{ i18n.requests }}</th><td>{{ health.requests }}</td></tr>
						</tbody>
					</table>
				</div>
			</div>
			<div class="column is-6">
				<div class="box">
					<p class="heading"><i class="fa-solid fa-users" aria-hidden="true"></i> {{ i18n.recentUsers }}</p>
					<table v-if="users.length" class="table is-fullwidth">
						<thead>
							<tr>
								<th>{{ i18n.user }}</th>
								<th>{{ i18n.email }}</th>
								<th>{{ i18n.registered }}</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="user in users" :key="user.ID">
								<td>{{ user.display_name }}</td>
								<td>{{ user.user_email }}</td>
								<td>{{ formatDate( user.user_registered ) }}</td>
							</tr>
						</tbody>
					</table>
					<p v-else class="has-text-grey">{{ i18n.noUsers }}</p>
				</div>
			</div>
		</div>
	</template>
</div>
<script>
{
	// 与插件 Wnd_Module_Vue 同形：module_data 由后端 build 前置的内联 <script> 注入，
	// 这里读取它建 Vue 实例；用 wkr_mount_vue 收尾，节点被摘除时自动卸载，防切换泄漏。
	const seed = typeof module_data === 'undefined' ? {} : module_data;
	const parent = document.querySelector('#admin-overview-app').parentNode;

	const options = {
		data() {
			return {
				site: Object.assign( { host: window.location.host }, seed.site || {} ),
				i18n: seed.i18n || {},
				health: { status: '', checks: { db: '', redis: '' }, requests: 0 },
				users: [],
				loading: true,
				error: '',
				requestId: 0,
			};
		},
		computed: {
			statusClass() {
				return this.health && this.health.status === 'ok' ? 'is-success' : 'is-danger';
			},
		},
		methods: {
			// requestId 防串：并发只让最后一次回包写入状态。
			async load() {
				const id = ++this.requestId;

				this.loading = true;
				this.error   = '';

				try {
					// health 恒返回 200，健康状态在 body 的 status 字段（ok / degraded），直接取 data 渲染。
					// 其余失败（含网络/解析异常）由公共层抛出，统一交下面 catch 透出 error.message。
					const [ health, users ] = await Promise.all( [
						wkr_query( 'health' ),
						wkr_query( 'users', { per_page: 5, orderby: 'user_registered', order: 'DESC' } ),
					] );

					if ( id !== this.requestId ) {
						return;
					}

					this.health = health || this.health;
					this.users  = ( users && users.items ) || [];
				} catch ( e ) {
					if ( id === this.requestId ) {
						this.error = e.message || String( e );
					}
				} finally {
					if ( id === this.requestId ) {
						this.loading = false;
					}
				}
			},
			statusClassOf( value ) {
				return value === 'ok' ? 'has-text-success' : 'has-text-grey';
			},
			formatDate( value ) {
				return value ? String( value ).slice( 0, 16 ) : '-';
			},
		},
		mounted() {
			this.load();
		},
		updated() {
			wkr_transition_height( parent, wkr_transition_time );
		},
	};

	wkr_mount_vue( '#admin-overview-app', options );
}
</script>
