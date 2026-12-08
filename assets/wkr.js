/*
 * 全站通用脚本：API 请求层 + 模块挂载层，前台主题与后台面板共用。
 *
 * WKR_API：登录、请求自动携带凭证、统一信封解析。令牌由服务端写入 httpOnly
 * cookie（wkr_token），浏览器自动携带，脚本读不到也不持久化，不处理续签头。
 * WKR_MODULES：把模块渲染到任意容器，模块 id 唯一入口；每次挂载独立实例，
 * 弹窗只是另一个容器。两段都不依赖面板外壳。
 *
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
/*
 * 全站模块挂载层：模块 id 是唯一入口，容器由调用方决定。
 *
 * 服务端 GET /api/module/{id}（主题模块为 /api/extra/module/{id}）由模块类直接返回类型、结构（模板与数据）和资源；
 * 本层按结构加载依赖、脚本与样式，每次挂载创建独立 Vue 实例，
 * 不在全局变量里传递模块数据。弹窗只是另一个容器，
 * dashboard、普通页面、侧栏都复用同一套挂载能力。
 *
 * 挂载流程：render(id) → ensure(id) 请求结构与资源 → 加载 deps、script、style
 * → 脚本执行时 register(id, 组件选项) → createApp 把组件渲染进容器
 * → 同容器旧实例先 dispose → 新实例加入 instances 并观察容器是否被移除。
 * 脚本不直接渲染，只通过 register 交出组件选项；模板来自接口返回的 structure.template。
 */
( function () {
	'use strict';

	/*
	 * components：脚本 register 进来的组件选项，按模块 id 索引。
	 * templates：接口返回的模板，按 id 索引，供模块脚本取用。
	 * loading：资源去重（按 src/href）与在途模块加载去重（按 id|params），值为对应 Promise。
	 * instances：当前存活的挂载实例，用于重复挂载时销毁同容器旧实例、容器移除时回收。
	 */
	const components = Object.create( null );
	const templates  = Object.create( null );
	const loading    = Object.create( null );
	const instances  = new Set();

	let base = '/api';

	function configure( options ) {
		const settings = options || {};

		if ( typeof settings.base === 'string' && settings.base !== '' ) {
			base = settings.base;
		}
	}

	/*
	 * 模块脚本通过动态 <script> 加载，执行结果不返回给加载器，
	 * register 是脚本把组件选项交给挂载层的入口：脚本执行时登记，ensure() 加载完后取用。
	 * 模板不在这里登记，它由接口返回，ensure() 写入 templates。
	 */
	function register( id, component ) {
		if ( typeof id === 'string' && id !== '' && component ) {
			components[ id ] = component;
		}
	}

	function template( id ) {
		return typeof templates[ id ] === 'string' ? templates[ id ] : '';
	}

	/*
	 * 资源按 URL 去重：同一地址只插入一次 DOM，后来者复用同一个 Promise。
	 * 失败的 Promise 会从 loading 移除，下次挂载可重新加载。
	 * deps 由 ensure 串行加载，主脚本与样式并行加载。
	 */
	function loadScript( src ) {
		if ( loading[ src ] ) {
			return loading[ src ];
		}

		loading[ src ] = new Promise( function ( resolve, reject ) {
			const script = document.createElement( 'script' );

			script.src     = src;
			script.async   = false;
			script.onload  = resolve;
			script.onerror = function () {
				delete loading[ src ];
				reject( new Error( 'Failed to load script: ' + src ) );
			};

			document.head.appendChild( script );
		} );

		return loading[ src ];
	}

	function loadStyle( href ) {
		if ( loading[ href ] ) {
			return loading[ href ];
		}

		loading[ href ] = new Promise( function ( resolve, reject ) {
			const link = document.createElement( 'link' );

			link.rel     = 'stylesheet';
			link.href    = href;
			link.onload  = resolve;
			link.onerror = function () {
				delete loading[ href ];
				reject( new Error( 'Failed to load style: ' + href ) );
			};

			document.head.appendChild( link );
		} );

		return loading[ href ];
	}

	/*
	 * id 是分层路径（如 extra/example/common/forms/nested），斜杠是分隔符，
	 * 必须按段编码。整体 encodeURIComponent 会把斜杠变成 %2F，后端当单段而 404。
	 * id 首段 extra 表示主题模块，请求时把 extra 提到类型段之前。
	 */
	function requestModule( id, params ) {
		const parts = String( id || '' ).split( '/' ).map( function ( part ) {
			return encodeURIComponent( part );
		} );

		let path = 'module/';

		if ( parts[0] === 'extra' ) {
			parts.shift();
			path = 'extra/module/';
		}

		return window.WKR_API.request( path + parts.join( '/' ), params || {} );
	}

	/*
	 * 模块加载全流程，按 id|params 去重，同一个 Promise 供并发挂载复用：
	 * 请求模块结构 → 存模板、数据 → 串行加载 deps（deps 脚本可能 register 组件）
	 * → 并行加载主脚本与样式 → 汇总模板、数据、已 register 的组件。
	 * 数据只在本次调用闭包里传递，不进全局表，随 Promise 结束被回收。
	 * 请求结束后从 loading 移除：它只做在途去重，不缓存结果；下次挂载重新请求。
	 */
	function ensure( id, params ) {
		const key   = id + '|' + JSON.stringify( params || {} );

		if ( loading[ key ] ) {
			return loading[ key ];
		}

		let data = {};

		loading[ key ] = requestModule( id, params )
			.then( function ( payload ) {
				const structure = ( payload && payload.structure ) || {};
				const assets    = ( payload && payload.assets ) || {};

				// 模板按 id 留存供脚本取用；数据留在闭包，不进全局表。
				templates[ id ] = typeof structure.template === 'string' ? structure.template : '';
				data            = structure.data && typeof structure.data === 'object' ? structure.data : {};

				const deps = Array.isArray( assets.deps ) ? assets.deps : [];

				return deps.reduce( function ( chain, src ) {
					return chain.then( function () {
						return loadScript( src );
					} );
				}, Promise.resolve() ).then( function () {
					return assets;
				} );
			} )
			.then( function ( assets ) {
				const script = typeof assets.script === 'string' && assets.script !== ''
					? loadScript( assets.script )
					: Promise.resolve( null );
				const style = typeof assets.style === 'string' && assets.style !== ''
					? loadStyle( assets.style )
					: Promise.resolve( null );

				return Promise.all( [ script, style ] );
			} )
			.then( function () {
				return {
					template: template( id ),
					moduleData: data,
					component: components[ id ] || null,
				};
			} )
			.finally( function () {
				delete loading[ key ];
			} );

		return loading[ key ];
	}

	/*
	 * 销毁一个实例：移出注册表、断开容器移除观察、卸载 Vue、删除挂载节点。
	 * 重复调用安全（实例已不在集合里就直接返回）。
	 */
	function dispose( handle ) {
		if ( ! instances.has( handle ) ) {
			return;
		}

		instances.delete( handle );

		if ( handle.observer ) {
			handle.observer.disconnect();
		}

		handle.app.unmount();

		if ( handle.host.parentNode ) {
			handle.host.parentNode.removeChild( handle.host );
		}
	}

	/*
	 * MutationObserver 的回调：宿主节点被外部 DOM 操作移除后回收实例，
	 * 避免路由切换或容器销毁后残留 Vue 实例。isConnected 为假即视为已移除。
	 */
	function observeInstances() {
		instances.forEach( function ( handle ) {
			if ( ! handle.host.isConnected ) {
				dispose( handle );
			}
		} );
	}

	let observer = null;

	function watchRemoval() {
		if ( observer || typeof MutationObserver === 'undefined' ) {
			return;
		}

		observer = new MutationObserver( observeInstances );
		observer.observe( document.body, { childList: true, subtree: true } );
	}

	/*
	 * 把模块挂到任意容器：容器里的旧模块先销毁，再创建独立实例。
	 * 返回的 handle 可主动 refresh / setParams / unmount，供弹窗与宿主页面使用。
	 */
	async function renderModule( container, id, params, options ) {
		const el = typeof container === 'string' ? document.querySelector( container ) : container;

		if ( ! el || typeof id !== 'string' || id === '' ) {
			throw new Error( 'Invalid module container or id' );
		}

		const loaded = await ensure( id, params );

		if ( ! loaded.component ) {
			throw new Error( 'Module component not registered: ' + id );
		}

		const state = Vue.reactive( {
			params: Object.assign( {}, params || {} ),
			revision: 1,
			moduleData: loaded.moduleData || {},
		} );

		const handle = { id: id, container: el, state: state, app: null, host: null, observer: null };

		handle.app = Vue.createApp( {
			render() {
				return Vue.h( loaded.component, {
					params: state.params,
					revision: state.revision,
					moduleData: state.moduleData,
				} );
			},
		} );

		instances.forEach( function ( item ) {
			if ( item.container === el ) {
				dispose( item );
			}
		} );

		handle.host = document.createElement( 'div' );
		handle.host.className = 'wkr-module';
		handle.host.setAttribute( 'data-module', id );
		el.appendChild( handle.host );
		handle.app.mount( handle.host );

		/*
		 * handle 是调用方持有的操控句柄：
		 * refresh / setParams 自增 revision 驱动模块重查（setParams 先改参数）；
		 * unmount 主动销毁。revision 与 params 都通过 props 传入组件。
		 */
		handle.refresh = function () {
			state.revision += 1;
		};

		handle.setParams = function ( patch ) {
			Object.keys( patch || {} ).forEach( function ( key ) {
				const value = patch[ key ];

				if ( value === '' || value === null || value === undefined ) {
					delete state.params[ key ];
					return;
				}

				state.params[ key ] = value;
			} );
			state.revision += 1;
		};

		handle.unmount = function () {
			dispose( handle );
		};

		instances.add( handle );
		watchRemoval();

		return handle;
	}

	function modalMarkup() {
		return '<div class="modal" id="wkr-module-modal">' +
			'<div class="modal-background"></div>' +
			'<div class="modal-content"><div class="box modal-entry"></div></div>' +
			'<button class="modal-close is-large" aria-label="Close"></button>' +
			'</div>';
	}

	async function modal( id, params ) {
		let root = document.querySelector( '#wkr-module-modal' );

		if ( ! root ) {
			document.body.insertAdjacentHTML( 'beforeend', modalMarkup() );
			root = document.querySelector( '#wkr-module-modal' );
		}

		root.classList.add( 'is-active' );

		const entry   = root.querySelector( '.modal-entry' );
		const handle  = await renderModule( entry, id, params );
		const cleanup = function () {
			root.classList.remove( 'is-active' );
			handle.unmount();
		};

		root.querySelector( '.modal-background' ).addEventListener( 'click', cleanup, { once: true } );
		root.querySelector( '.modal-close' ).addEventListener( 'click', cleanup, { once: true } );

		return handle;
	}

	window.WKR_MODULES = {
		configure: configure,
		register: register,
		template: template,
		render: renderModule,
		modal: modal,
	};

} )();
