/*
 * 文章编辑器构建器：装载、回填、term 选择与保存逻辑收敛到公共层。
 *
 * 与 assets/list.js 同一模式：postEditorModule(config) 生成普通 Vue component
 * options，入口模块与各类型专属表单复用同一套逻辑，config 可补充或覆盖
 * data / methods / mounted（如入口模块的类型分发换挂）。只依赖 WKR_MODULES
 * 与 WKR_API，任何容器挂载都能复用；modulePath 与模板由公共层按脚本路径注入。
 *
 * 数据契约：moduleData 提供 post_id / post_type / form_module / confirm_delete；
 * 装载走 GET /api/query/post/edit，保存 POST /api/action/post/insert，
 * 删除 POST /api/action/post/delete，保存成功跳回 #module=posts。
 */
( function () {
	'use strict';

	if ( ! window.WKR_MODULES ) {
		return;
	}

	const DEFAULT_STATUS_OPTIONS = [ 'publish', 'draft', 'pending' ];

	function statusOptions( moduleData ) {
		const options = moduleData && moduleData.status_options;

		if ( ! options || typeof options !== 'object' ) {
			return DEFAULT_STATUS_OPTIONS;
		}

		return Object.keys( options );
	}

	window.WKR_MODULES.postEditorModule = function ( editorConfig ) {
		const config = editorConfig || {};

		function flatten( nodes, depth, out ) {
			( nodes || [] ).forEach( function ( node ) {
				out.push( { id: Number( node.term_taxonomy_id ), name: String( node.name ), depth: depth } );
				flatten( node.children, depth + 1, out );
			} );

			return out;
		}

		const baseData = function () {
			return {
				postId:   Number( this.moduleData.post_id ) || 0,
				postType: String( this.moduleData.post_type || 'post' ),
				form: {
					post_title: '',
					post_name: '',
					post_content: '',
					post_excerpt: '',
					post_status: 'pending',
				},
				meta: {},        // 装载到的 meta，保存时原样回传
				selected: {},    // taxonomy => [term_taxonomy_id] 已选分类项
				termOptions: {}, // taxonomy => 层级树（来自装载接口）
				flatTerms: {},   // taxonomy => 平铺节点 { id, name, depth }
				loading: true,
				saving: false,
				error: '',
				fieldErrors: {}, // 字段名到错误消息，来自 422 的 error.errors
				message: '',
			};
		};

		const baseMethods = {
			async load() {
				this.loading    = true;
				this.error      = '';
				this.fieldErrors = {};

				const params = this.postId > 0 ? { id: String( this.postId ) } : { post_type: this.postType };

				try {
					const data = await window.WKR_API.request( 'query/post/edit', params );
					const post = data.post || {};

					this.postId   = Number( post.ID ) || 0;
					this.postType = String( post.post_type || this.postType );

					this.form.post_title   = String( post.post_title || '' );
					this.form.post_name    = String( post.post_name || '' );
					this.form.post_content = String( post.post_content || '' );
					this.form.post_excerpt = String( post.post_excerpt || '' );
					const statusNames = statusOptions( this.moduleData );
					this.form.post_status  = statusNames.indexOf( String( post.post_status || '' ) ) >= 0
						? String( post.post_status )
						: 'pending';

					this.meta        = data.meta && typeof data.meta === 'object' ? data.meta : {};
					this.termOptions = data.term_options && typeof data.term_options === 'object' ? data.term_options : {};

					this.selected = {};
					Object.keys( this.termOptions ).forEach( function ( taxonomy ) {
						this.selected[ taxonomy ] = [];
					}, this );

					Object.keys( data.terms || {} ).forEach( function ( taxonomy ) {
						this.selected[ taxonomy ] = ( data.terms[ taxonomy ] || [] ).map( function ( term ) {
							return Number( term.term_taxonomy_id );
						} );
					}, this );

					const flatTerms = {};
					Object.keys( this.termOptions ).forEach( function ( taxonomy ) {
						flatTerms[ taxonomy ] = flatten( this.termOptions[ taxonomy ], 0, [] );
					}, this );
					this.flatTerms = flatTerms;
				} catch ( error ) {
					this.error = error.message;
				} finally {
					this.loading = false;
				}
			},
			isChecked( taxonomy, termTaxonomyId ) {
				return ( this.selected[ taxonomy ] || [] ).indexOf( termTaxonomyId ) >= 0;
			},
			toggleTerm( taxonomy, termTaxonomyId ) {
				const ids = this.selected[ taxonomy ] || [];
				const at  = ids.indexOf( termTaxonomyId );

				if ( at >= 0 ) {
					ids.splice( at, 1 );
				} else {
					ids.push( termTaxonomyId );
				}

				this.selected[ taxonomy ] = ids;
			},
			payload() {
				const post = {
					post_title:   this.form.post_title,
					post_name:    this.form.post_name,
					post_content: this.form.post_content,
					post_excerpt: this.form.post_excerpt,
					post_status:  this.form.post_status,
					post_type:    this.postType,
				};

				if ( this.postId > 0 ) {
					post.ID = this.postId;
				}

				const term = {};
				Object.keys( this.selected ).forEach( function ( taxonomy ) {
					if ( this.selected[ taxonomy ].length > 0 ) {
						term[ taxonomy ] = this.selected[ taxonomy ];
					}
				}, this );

				return { post: post, meta: this.meta, term: term };
			},
			async save() {
				this.saving      = true;
				this.error       = '';
				this.fieldErrors = {};
				this.message     = '';

				try {
					const result = await window.WKR_API.request( 'action/post/insert', {}, { method: 'POST', body: this.payload() } );

					// 新建保存后记下落库 ID：后续保存转为更新，删除按钮随之出现。
					if ( result && result.ID ) {
						this.postId = Number( result.ID );
					}

					this.message = String( this.moduleData.saved_text || 'Saved' );
				} catch ( error ) {
					this.applyFieldErrors( error );
				} finally {
					this.saving = false;
				}
			},
			applyFieldErrors( apiError ) {
				this.fieldErrors = {};
				this.error       = apiError.message;

				if ( ! apiError.errors || typeof apiError.errors !== 'object' ) {
					return;
				}
				if ( Object.keys( apiError.errors ).length === 0 ) {
					return;
				}

				// 有字段级错误时由输入框下方逐项展示，顶部不再重复整段消息。
				this.fieldErrors = apiError.errors;
				this.error       = '';
			},
			async destroy() {
				if ( ! window.confirm( String( this.moduleData.confirm_delete || 'Delete this post?' ) ) ) {
					return;
				}

				this.saving = true;
				this.error  = '';

				try {
					await window.WKR_API.request(
						'action/post/delete',
						{},
						{ method: 'POST', body: { post: { ID: this.postId } } }
					);

					// 编辑对象已删除，回列表是唯一合理去向。
					window.location.hash = '#module=posts';
				} catch ( error ) {
					this.error = error.message;
				} finally {
					this.saving = false;
				}
			},
		};

		const options = {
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
				const extra = config.data ? config.data.call( this ) : {};

				return Object.assign( baseData.call( this ), extra );
			},
			methods: Object.assign( {}, baseMethods, config.methods || {} ),
			watch: Object.assign(
				{
					form: {
						deep: true,
						handler: function () {
							this.fieldErrors = {};
						},
					},
				},
				config.watch || {}
			),
		};

		options.mounted = config.mounted
			? config.mounted
			: function () {
				this.load();
			};

		return options;
	};
} )();
