/**
 * @link https://www.tiny.cloud/docs/ui-components/dialog/#dialogdataandstate
 * 自定义图片插件：随编辑器按需加载，依赖公共层已提供 wkr_upload_attachment / wkr_request_api / wkr_format_api_error。
 */
tinymce.PluginManager.add('wkrimage', function (editor, url) {
	let config = editor.getParam('wkr_config');
	let showError = function (error) {
		let text = (error && error.message) ? wkr_format_api_error(error) : 'Upload failed';
		editor.windowManager.alert(text);
	};
	let openDialog = function () {
		return editor.windowManager.open({
			title: '',
			body: {
				type: 'panel',
				items: [{
					type: 'dropzone',
					name: 'fileinput'
				}, {
					type: 'htmlpanel', // A HTML panel component
					html: '<div style="text-align:center;"><img id="wkr-single-img" src="" style="max-width: 100%;"></div>'
				}, {
					type: 'input',
					name: 'title',
					label: 'Title'
				},]
			},
			buttons: [{
				type: 'cancel',
				text: 'Close'
			}, {
				type: 'submit',
				text: 'Insert',
				primary: true
			}],
			img: {},
			// 提交
			onSubmit: function (api) {
				let data = api.getData();
				if (data.title) {
					img.alt = data.title;
				}
				img.removeAttribute('id');
				img.removeAttribute('style');
				editor.insertContent(img.outerHTML);
				api.close();
			},
			onChange: async function (api, details) {
				// 非文件字段变动
				if ('fileinput' !== details.name) {
					return false;
				}

				// 获取节点
				img = document.querySelector('#wkr-single-img');

				let data = api.getData();

				// 上传文件
				let file = data.fileinput[0];
				if (!file) {
					return false;
				}
				try {
					const { width, height } = await getImageSizeFromFile(file);

					if (config.oss_direct_upload) {
						let sign_data = {
							'post_parent': config.post_parent,
						};
						let file_info = await wkr_upload_attachment(file, sign_data);
						if (file_info) {
							img.src = file_info.url;
							img.dataset.id = file_info.id;
							img.width = width;
							img.height = height;
							img.loading = 'lazy';
						}
					} else {
						let formdata = new FormData();
						formdata.append('wkr_file', file);
						formdata.append('post_parent', config.post_parent);

						// 本地上传预留：后端端点尚未实现，此处保留分支，改用 fetch 对齐项目 HTTP 栈。
						let file_info = await wkr_upload_to_local_server(formdata, config.upload_url);
						if (file_info) {
							img.src = file_info.url;
							img.dataset.id = file_info.id;
							img.width = width;
							img.height = height;
							img.loading = 'lazy';
						}
					}
				} catch (error) {
					showError(error);
				}
			},
		});

		// 本地上传预留：POST 到本地服务器，返回信封 { status, msg, data:{ id, url } }。
		async function wkr_upload_to_local_server(form_data, upload_url) {
			const response = await fetch(upload_url, {
				method: 'POST',
				body: form_data,
				credentials: 'same-origin',
			});
			const result = await response.json();
			if (!response.ok || result.status <= 0) {
				throw new Error(result.msg || 'Upload failed');
			}
			return result.data;
		}
	};

	async function getImageSizeFromFile(file) {
		return new Promise((resolve, reject) => {
			const reader = new FileReader();
			reader.onload = function (e) {
				const img = new Image();
				img.onload = function () {
					resolve({ width: img.width, height: img.height });
				};
				img.onerror = reject;
				img.src = e.target.result;
			};
			reader.onerror = reject;
			reader.readAsDataURL(file);
		});
	}

	// 注册一个工具栏按钮名称
	editor.ui.registry.addButton('wkrimage', {
		icon: 'image',
		onAction: function () {
			openDialog();
		}
	});

	// 注册一个菜单项名称 menu/menubar
	editor.ui.registry.addMenuItem('wkrimage', {
		text: 'WKR Image',
		onAction: function () {
			openDialog();
		}
	});

	return {
		getMetadata: function () {
			return {
				//插件名和链接会显示在“帮助”→“插件”→“已安装的插件”中
				name: 'WKR Image', //插件名称
				url: 'https://wndwp.com', //作者网址
			};
		}
	};
});
