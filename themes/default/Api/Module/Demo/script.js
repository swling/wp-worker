/*
 * 主题新增模块脚本：只依赖公共层，请求同主题下的 action。
 *
 * 组件选项经 register() 登记，id 由公共层从脚本路径反推（extra/demo），
 * 对应后端 App\Theme\Api\Module\Demo（请求 /api/extra/module/demo），模板自动注入。
 *
 * 流程：register() 登记组件 → 模板由公共层按 id 注入
 * → 表单提交调用 extra/action/demo，回包写入 result；revision 变化时清空结果。
 */
( function () {
	'use strict';

	const api     = window.WKR_API;
	const modules = window.WKR_MODULES;

	modules.register( {
		props: {
			params: Object,
			revision: Number,
			moduleData: Object,
		},
		data() {
			return { busy: false, message: '', result: '' };
		},
		watch: {
			revision() {
				this.result = '';
			},
		},
		methods: {
			async callAction() {
				this.busy = true;

				try {
					const data = await api.request(
						'extra/action/demo',
						{},
						{ method: 'POST', body: { message: this.message } }
					);

					this.result = JSON.stringify( data, null, 2 );
				} catch ( error ) {
					this.result = error.message;
				} finally {
					this.busy = false;
				}
			},
		},
	} );
} )();
