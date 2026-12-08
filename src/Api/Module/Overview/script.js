/*
 * 概览模块：站点信息（模块数据）、健康探测与用户统计，复用现有查询接口。
 * 不新增后端接口；模板由 PHP 提供并已翻译，故障用 503 表达但响应体完整。
 *
 * 组件选项经 register() 登记，id 由公共层从脚本路径反推（overview），
 * 对应后端 App\Api\Module\Overview（请求 /api/module/overview），模板自动注入。
 *
 * 流程：register() 登记组件 → mounted 首次 load() 并发请求健康与用户
 * → revision 变化（宿主从外部触发刷新）再次 load()。每个请求带自增 requestId，
 * 只有最新请求的回包会写入状态，避免并发返回顺序错乱覆盖。
 */
( function () {
	'use strict';

	const modules = window.WKR_MODULES;

	modules.register( {
		props: {
			revision: {
				type: Number,
				default: 0,
			},
			moduleData: {
				type: Object,
				default: function () {
					return {};
				},
			},
		},
		data() {
			return {
				site: Object.assign( { host: window.location.host }, this.moduleData.site || {} ),
				health: null,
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
		watch: {
			revision() {
				this.load();
			},
		},
		methods: {
			// requestId 防串：并发请求只让最后一次回包更新状态。
			async load() {
				const id = ++this.requestId;

				this.loading = true;
				this.error   = '';

				try {
					const result = await Promise.all( [
						window.WKR_API.request( 'query/health', {}, { acceptFailure: true } ),
						window.WKR_API.request( 'query/users', {
							per_page: 5,
							orderby: 'user_registered',
							order: 'DESC',
						} ),
					] );

					if ( id !== this.requestId ) {
						return;
					}

					this.health = result[ 0 ];
					this.users  = result[ 1 ].items;
				} catch ( e ) {
					if ( id === this.requestId ) {
						this.error = e.message;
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
	} );
} )();
