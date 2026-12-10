/*
 * 文章编辑器入口模块：类型表单分发器，无表单本体。
 *
 * form_module 指向类型专属表单（post-editor/{type} 或 extra 前缀的主题表单）时，
 * mounted 跳转 hash 由面板外壳换挂对应模块——render() 按容器销毁旧实例，自行换挂
 * 拿不到正确容器，会残留入口实例。装载/保存/删除逻辑在 assets/post-editor.js
 * 的 postEditorModule 构建器里，入口只负责分发的 mounted 覆盖。
 */
( function () {
	'use strict';

	const modules = window.WKR_MODULES;

	modules.register(
		modules.postEditorModule( {
			mounted() {
				const formModule = String( this.moduleData.form_module || 'post-editor' );

				if ( formModule !== 'post-editor' ) {
					const params = { post_type: String( this.moduleData.post_type || 'post' ) };

					if ( this.postId > 0 ) {
						params.post_id = String( this.postId );
					}

					const query = Object.keys( params ).map( function ( key ) {
						return key + '=' + encodeURIComponent( params[ key ] );
					} ).join( '&' );

					window.location.hash = '#module=' + formModule + '&' + query;
					return;
				}

				this.load();
			},
		} )
	);
} )();
