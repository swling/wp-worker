/*
 * 列表模块构建器：筛选状态、重查、分页与请求防串收敛到公共层。
 *
 * 只依赖 WKR_MODULES 与 WKR_API，不依赖面板外壳；构造出的仍是普通 Vue
 * component options，任何容器挂载本模块都能复用。具体列表只声明接口路径、
 * 默认筛选、额外查询参数与列渲染。
 *
 * 流程：config 决定 endpoint、默认筛选、附加查询与列渲染 → 生成组件选项；
 * mounted 与 revision 变化触发 load()，update() 改筛选（非翻页回第一页），
 * prev/next 改页码。load() 用自增 requestId 防串，只让最新回包写状态。
 * 查询参数由 queryParams 统一拼入 per_page 与 omit_content；组件选项交回 register 后，
 * id 与模板由公共层按脚本路径注入，config 不再声明 id。
 */
( function () {
	'use strict';

	if ( ! window.WKR_MODULES ) {
		return;
	}

	window.WKR_MODULES.listModule = function ( config ) {
		const endpoint   = config.endpoint || '';
		const defaults   = config.defaults || {};
		const perPage    = config.perPage || 20;
		const extraQuery = config.queryParams || {};

		function formatDate( value ) {
			return value ? String( value ).slice( 0, 16 ) : '-';
		}

		const baseMethods = {
			async load() {
				const id     = ++this.requestId;
				const params = this.queryParams;

				this.loading = true;
				this.error   = '';

				try {
					const data = await window.WKR_API.request( endpoint, params );

					if ( id !== this.requestId ) {
						return;
					}

					this.items   = data.items;
					this.page    = this.filters.page;
					this.hasMore = data.has_more;
					this.loaded  = true;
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
			// 非翻页条件变化回到第一页，避免停留在越界页。
			update( patch ) {
				Object.keys( patch || {} ).forEach( ( key ) => {
					this.filters[ key ] = patch[ key ];
				} );

				if ( ! Object.prototype.hasOwnProperty.call( patch, 'page' ) ) {
					this.filters.page = 1;
				}

				this.load();
			},
			prev() {
				if ( this.page > 1 ) {
					this.update( { page: this.page - 1 } );
				}
			},
			next() {
				if ( this.hasMore ) {
					this.update( { page: this.page + 1 } );
				}
			},
			formatDate: formatDate,
		};

		return {
			props: {
				params: {
					type: Object,
					default: function () {
						return {};
					},
				},
				moduleData: {
					type: Object,
					default: function () {
						return {};
					},
				},
				revision: {
					type: Number,
					default: 0,
				},
			},
			data() {
				const base = {
					filters: Object.assign( {}, defaults, this.params ),
					items: [],
					page: 1,
					hasMore: false,
					loading: false,
					error: '',
					loaded: false,
					requestId: 0,
				};

				return typeof config.data === 'function'
					? Object.assign( base, config.data.call( this ) )
					: base;
			},
			computed: Object.assign(
				{
					queryParams() {
						return Object.assign( {}, this.filters, extraQuery, {
							per_page: perPage,
							omit_content: 'true',
						} );
					},
				},
				config.computed || {}
			),
			watch: Object.assign(
				{
					// 外部 revision 变化时用传入参数重建筛选并重查。
					revision() {
						this.filters = Object.assign( {}, defaults, this.params );
						this.load();
					},
				},
				config.watch || {}
			),
			mounted() {
				this.load();

				if ( typeof config.mounted === 'function' ) {
					config.mounted.call( this );
				}
			},
			methods: Object.assign( baseMethods, config.methods || {} ),
		};
	};
} )();
