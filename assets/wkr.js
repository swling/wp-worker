/*
 * 全站 API 请求基础层：登录、请求自动携带凭证、统一信封解析。
 *
 * 浏览器令牌由服务端写入 httpOnly cookie（wkr_token），浏览器自动携带，
 * 脚本读不到；本层不再持久化令牌，也不处理 X-Renewed-Token（服务端自行续签）。
 * 不依赖任何框架，前台主题与后台面板共用；暴露全局 window.WKR_API。
 * 路径默认按 /api 前缀拼接；api_only 站点由宿主页面设 base 为空串。
 */
( function () {
	'use strict';

	const DEFAULT_BASE = '/api';
	const LOGIN_PATH   = 'action/auth/login';
	const LOGOUT_PATH  = 'action/auth/logout';
	const UNAUTHORIZED = 401;

	let base = DEFAULT_BASE;

	function configure( options ) {
		const settings = options || {};

		if ( typeof settings.base === 'string' ) {
			base = settings.base;
		}
	}

	function joined( path ) {
		const clean = String( path || '' );

		if ( clean === '' || clean.charAt( 0 ) === '/' || /^https?:\/\//i.test( clean ) ) {
			return clean;
		}

		return base + '/' + clean;
	}

	function apiError( response, body ) {
		const message = body && body.msg ? body.msg : 'Request failed (' + response.status + ')';
		const error   = new Error( message );

		error.status = response.status;
		error.code   = body && body.error && body.error.code ? body.error.code : '';

		return error;
	}

	/*
	 * path 以 / 或 http 开头时按完整地址请求，否则拼 base。
	 * params 是查询串对象；options 支持 method / body / acceptFailure。
	 * 所有请求都带凭证，由浏览器自动附上同源 cookie。
	 */
	async function request( path, params, options ) {
		const opts    = options || {};
		const query   = new URLSearchParams();
		const method  = opts.method || 'GET';
		const headers = { 'Accept': 'application/json' };

		Object.keys( params || {} ).forEach( function ( key ) {
			const value = params[ key ];

			if ( value !== '' && value !== null && value !== undefined ) {
				query.set( key, String( value ) );
			}
		} );

		const suffix = query.toString();
		let url      = joined( path );

		if ( suffix !== '' ) {
			url += ( url.indexOf( '?' ) < 0 ? '?' : '&' ) + suffix;
		}

		const init = { method: method, headers: headers, credentials: 'include' };

		if ( opts.body !== undefined ) {
			headers['Content-Type'] = 'application/json';
			init.body = JSON.stringify( opts.body );
		}

		const response = await fetch( url, init );
		const body     = await response.json();

		if ( response.status === UNAUTHORIZED ) {
			// 凭证已失效时不在此跳转，交由宿主页面决定去向（避免公共层耦合路由）。
			throw apiError( response, body );
		}

		if ( ! body ) {
			throw new Error( 'Invalid response' );
		}
		if ( ! opts.acceptFailure && ( ! response.ok || body.status !== 200 ) ) {
			throw apiError( response, body );
		}

		return body.data;
	}

	async function login( username, password ) {
		return request( LOGIN_PATH, {}, {
			method: 'POST',
			body: { username: username, password: password },
		} );
	}

	async function logout() {
		return request( LOGOUT_PATH, {}, { method: 'POST' } );
	}

	window.WKR_API = {
		configure: configure,
		request: request,
		login: login,
		logout: logout,
	};
} )();
