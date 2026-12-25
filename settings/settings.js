/*
 * 系统设置页公共逻辑：挂载服务端下发的表单结构，经 update-config 动作写回。
 * 这里不做字段声明或界面生成；新增分组直接改 settings/index.php、$groups 和一份 forms/{group}.php。
 */
( function () {
	'use strict';

	const config = typeof settings_data !== 'undefined' ? settings_data : {};

	// 会话在设置页过期时（公共层 401 广播）跳回面板登录，而非让用户困在报错的表单页。
	window.addEventListener( 'wkr:unauthorized', function () {
		window.location.assign( String( config.dashboardPath || '/dashboard' ) );
	} );

	function bindTopbar() {
		const localeSelect = document.getElementById( 'settings-locale' );
		const logoutButton = document.getElementById( 'settings-logout' );

		localeSelect.addEventListener( 'change', function () {
			const localeValue = localeSelect.value;

			if ( ! localeValue || localeValue === config.locale ) {
				return;
			}

			const maxAge = 3600 * 24 * 365;

			document.cookie = 'wkr_lang=' + encodeURIComponent( localeValue ) + '; path=/; max-age=' + maxAge + '; samesite=Lax';

			const url = new URL( window.location.href );

			url.searchParams.set( 'lang', localeValue );
			window.location.assign( url.href );
		} );

		logoutButton.addEventListener( 'click', async function () {
			await wkr_logout();
			window.location.reload();
		} );
	}

	bindTopbar();
	wkr_render_form( '#settings-form', config.form );
} )();
