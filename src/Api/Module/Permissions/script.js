/*
 * 权限查看模块：读 GET /api/query/auth/session，把登录状态、角色与能力原样展示。
 *
 * 本模块不判断权限，也不新增后端接口；会话接口返回什么就显示什么，
 * 方便对照测试 CapabilityMap 的角色映射与 Auth 的令牌解析结果。
 */
( function () {
	'use strict';

	const modules = window.WKR_MODULES;
	const wkrApi  = window.WKR_API;

	modules.register( {
		data() {
			return {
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
			async loadSession() {
				this.loading = true;
				this.error   = '';

				try {
					this.session = await wkrApi.request( 'query/auth/session' );
				} catch ( error ) {
					this.error = error.message;
				} finally {
					this.loading = false;
				}
			},
		},
		mounted() {
			this.loadSession();
		},
	} );
} )();
