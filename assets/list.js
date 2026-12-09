/*
 * 列表模块构建器：筛选状态、重查、分页与请求防串收敛到公共层。
 *
 * 只依赖 WKR_MODULES 与 WKR_API，不依赖面板外壳；构造出的仍是普通 Vue
 * component options，任何容器挂载本模块都能复用。具体列表只声明接口路径、
 * 默认筛选、额外查询参数与列渲染。
 *
 * 流程：listConfig 决定 endpoint、默认筛选、附加查询与列渲染 → 生成组件选项；
 * mounted 与 revision 变化触发 load()，update() 改筛选（非翻页回第一页），
 * prev/next 改页码。load() 用自增 requestId 防串，只让最新回包写状态。
 * 查询参数由 queryParams 统一拼入 per_page 与 omit_content；组件选项交回 register 后，
 * modulePath 与模板由公共层按脚本路径注入，listConfig 不再声明 modulePath。
 */
( function () {
	'use strict';

	if ( ! window.WKR_MODULES ) {
		return;
	}

	window.WKR_MODULES.listModule = function ( listConfig ) {
		const endpoint   = listConfig.endpoint || '';
		const defaults   = listConfig.defaults || {};
		const perPage    = listConfig.perPage || 20;
		const extraQuery = listConfig.queryParams || {};

		function formatDate( dateValue ) {
			return dateValue ? String( dateValue ).slice( 0, 16 ) : '-';
		}

		const baseMethods = {
			async load() {
				const requestSequence = ++this.requestId;
				const params          = this.queryParams;

				this.loading = true;
				this.error   = '';

				try {
					const responseData = await window.WKR_API.request( endpoint, params );

					if ( requestSequence !== this.requestId ) {
						return;
					}

					this.items   = responseData.items;
					this.page    = Number( this.filters.page ) || 1;
					this.hasMore = responseData.has_more;
					this.loaded  = true;
				} catch ( error ) {
					if ( requestSequence === this.requestId ) {
						this.error = error.message;
					}
				} finally {
					if ( requestSequence === this.requestId ) {
						this.loading = false;
					}
				}
			},
			// 非翻页条件变化回到第一页，避免停留在越界页。
			update( patch ) {
				const paramPatch = patch || {};

				Object.keys( paramPatch ).forEach( ( paramName ) => {
					this.filters[ paramName ] = paramPatch[ paramName ];
				} );

				if ( ! Object.prototype.hasOwnProperty.call( paramPatch, 'page' ) ) {
					this.filters.page = 1;
				}

				// 宿主接管参数时上报当前筛选，由 revision 变化触发重查；否则本地重查。
				if ( typeof this.onParamsChange === 'function' ) {
					this.onParamsChange( Object.assign( {}, this.filters ) );
					return;
				}

				this.load();
			},
			prev() {
				const currentPage = Number( this.filters.page );

				if ( currentPage > 1 ) {
					this.update( { page: currentPage - 1 } );
				}
			},
			next() {
				if ( this.hasMore ) {
					this.update( { page: Number( this.filters.page ) + 1 } );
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
				onParamsChange: {
					type: Function,
					default: null,
				},
			},
			data() {
				const baseState = {
					filters: Object.assign( {}, defaults, this.params ),
					items: [],
					page: 1,
					hasMore: false,
					loading: false,
					error: '',
					loaded: false,
					requestId: 0,
				};

				return typeof listConfig.data === 'function'
					? Object.assign( baseState, listConfig.data.call( this ) )
					: baseState;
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
				listConfig.computed || {}
			),
			watch: Object.assign(
				{
					// 外部 revision 变化时用传入参数重建筛选并重查。
					revision() {
						this.filters = Object.assign( {}, defaults, this.params );
						this.load();
					},
				},
				listConfig.watch || {}
			),
			mounted() {
				this.load();

				if ( typeof listConfig.mounted === 'function' ) {
					listConfig.mounted.call( this );
				}
			},
			methods: Object.assign( baseMethods, listConfig.methods || {} ),
		};
	};
} )();
