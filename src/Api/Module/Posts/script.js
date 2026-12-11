/*
 * 文章列表模块：复用 GET /api/query/posts，不另造接口。
 *
 * 通用筛选、重查、分页与请求防串由 WKR_MODULES.listModule 提供，
 * 本文件只声明接口路径、默认筛选与文章列表专属的列渲染。
 * 状态筛选不放进来：公开接口的状态白名单只有 publish，放宽会改变对外安全边界。
 *
 * 流程：listModule(config) 生成组件选项 → register() 登记（id 由公共层从
 * 脚本路径反推为 posts，模板自动注入）→ 公共层负责 mounted/revision 触发 load、
 * 筛选变化回第一页、请求防串与分页；本文件补充类型筛选、排序切换、terms 列渲染。
 */
( function () {
	'use strict';

	const modules = window.WKR_MODULES;

	modules.register(
		modules.listModule( {
			endpoint: 'query/posts',
			queryParams: {
				// 面板查询走 context=admin：持有 edit_posts 时可按已知状态过滤，缺省查全部状态。
				context: 'admin',
			},
			defaults: {
				type: '',
				status: '',
				search: '',
				orderby: 'post_date',
				order: 'DESC',
			},
			data() {
				const types = Array.isArray( this.moduleData.types ) && this.moduleData.types.length
					? this.moduleData.types
					: [ 'post', 'page' ];

				const statuses = Array.isArray( this.moduleData.statuses ) && this.moduleData.statuses.length
					? this.moduleData.statuses
					: [ 'publish', 'pending', 'draft', 'auto-draft' ];

				return {
					types: types,
					typeLabels: this.moduleData.type_labels || {},
					statuses: statuses,
					statusLabels: this.moduleData.status_labels || {},
					searchDraft: String( this.params.search || '' ),
				};
			},
			computed: {
				orderValue() {
					return this.filters.orderby + ':' + this.filters.order;
				},
			},
			watch: {
				'filters.search'( value ) {
					this.searchDraft = value;
				},
			},
			methods: {
				openEditor( postId ) {
					window.location.hash = postId > 0
						? '#module=post-editor&post_id=' + postId
						: '#module=post-editor';
				},
				typeClass( value ) {
					return this.filters.type === value ? 'is-link' : 'is-light';
				},
				statusClass( value ) {
					return ( this.filters.status || '' ) === value ? 'is-link' : 'is-light';
				},
				statusText( value ) {
					return this.statusLabels[ value ] || value;
				},
				typeText( value ) {
					return this.typeLabels[ value ] || value;
				},
				setOrder( value ) {
					const parts = String( value ).split( ':' );

					this.update( { orderby: parts[ 0 ], order: parts[ 1 ] } );
				},
				clearSearch() {
					this.searchDraft = '';
					this.update( { search: '' } );
				},
				termText( item ) {
					const groups = Object.keys( item.terms || {} );
					const names  = [];

					groups.forEach( function ( group ) {
						item.terms[ group ].forEach( function ( term ) {
							names.push( term.name );
						} );
					} );

					return names.join( ', ' );
				},
			},
		} )
	);
} )();
