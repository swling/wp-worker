/*
 * page 类型编辑表单：编辑逻辑在公共构建器 assets/post-editor.js（deps 先于本脚本加载），
 * 本文件只按自身路径 post-editor/page 登记组件；装载/保存与通用表单同一套接口。
 */
( function () {
	'use strict';

	window.WKR_MODULES.register( window.WKR_MODULES.postEditorModule() );
} )();
