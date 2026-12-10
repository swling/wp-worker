/*
 * 全站通用脚本：API 请求层 + 模块挂载层，前台主题与后台面板共用。
 *
 * WKR_API：登录、请求自动携带凭证、统一信封解析。令牌由服务端写入 httpOnly
 * cookie（wkr_token），浏览器自动携带，脚本读不到也不持久化，不处理续签头。
 * WKR_MODULES：把模块渲染到任意容器，模块路径是唯一入口；每次挂载独立实例，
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

	let apiBase = DEFAULT_BASE;

	function configure( options ) {
		const settings = options || {};

		if ( typeof settings.base === 'string' ) {
			apiBase = settings.base;
		}
	}

	function buildApiPath( relativePath ) {
		const apiPath = String( relativePath || '' );

		if ( apiPath === '' || apiPath.charAt( 0 ) === '/' || /^https?:\/\//i.test( apiPath ) ) {
			return apiPath;
		}

		return apiBase + '/' + apiPath;
	}

	function createApiError( response, responseBody ) {
		const message   = responseBody && responseBody.msg ? responseBody.msg : 'Request failed (' + response.status + ')';
		const error     = new Error( message );
		const errorBody = responseBody && responseBody.error ? responseBody.error : {};

		error.status = response.status;
		error.code   = errorBody.code || '';
		error.errors = {};

		// 422 的字段级错误随错误对象一起抛出，表单据此定位到具体输入。
		if ( errorBody.errors && typeof errorBody.errors === 'object' ) {
			error.errors = errorBody.errors;
		}

		return error;
	}

	/*
	 * relativePath 以 / 或 http 开头时按完整地址请求，否则拼 apiBase。
	 * params 是查询串对象；options 支持 method / body / acceptFailure。
	 * 所有请求都带凭证，由浏览器自动附上同源 cookie。
	 */
	async function request( apiPath, params, options ) {
		const requestOptions = options || {};
		const queryParams    = new URLSearchParams();
		const method         = requestOptions.method || 'GET';
		const headers = { 'Accept': 'application/json' };

		Object.keys( params || {} ).forEach( function ( paramName ) {
			const paramValue = params[ paramName ];

			if ( paramValue !== '' && paramValue !== null && paramValue !== undefined ) {
				queryParams.set( paramName, String( paramValue ) );
			}
		} );

		const queryString = queryParams.toString();
		let requestUrl    = buildApiPath( apiPath );

		if ( queryString !== '' ) {
			requestUrl += ( requestUrl.indexOf( '?' ) < 0 ? '?' : '&' ) + queryString;
		}

		const fetchOptions = { method: method, headers: headers, credentials: 'include' };

		if ( requestOptions.body !== undefined ) {
			headers['Content-Type'] = 'application/json';
			fetchOptions.body = JSON.stringify( requestOptions.body );
		}

		const response     = await fetch( requestUrl, fetchOptions );
		const responseBody = await response.json();

		if ( response.status === UNAUTHORIZED ) {
			// 凭证已失效时不在此跳转，交由宿主页面决定去向（避免公共层耦合路由）。
			throw createApiError( response, responseBody );
		}

		if ( ! responseBody ) {
			throw new Error( 'Invalid response' );
		}
		if ( ! requestOptions.acceptFailure && ( ! response.ok || responseBody.status !== 200 ) ) {
			throw createApiError( response, responseBody );
		}

		return responseBody.data;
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
 * 全站模块挂载层：模块路径是唯一入口，容器由调用方决定。
 *
 * 服务端 GET /api/module/{modulePath}（主题模块为 /api/extra/module/{modulePath}）由模块类直接返回类型、结构（模板与数据）和资源；
 * 本层按结构加载依赖、脚本与样式，每次挂载创建独立 Vue 实例，
 * 不在全局变量里传递模块数据。弹窗只是另一个容器，
 * dashboard、普通页面、侧栏都复用同一套挂载能力。
 *
 * 挂载流程：render(modulePath) → loadModuleResources(modulePath) 请求结构与资源 → 加载 deps、script、style
 * → 脚本执行时 register(component) → createApp 把组件渲染进容器
 * → 同容器旧实例先 disposeInstance → 新实例加入 instances 并观察容器是否被移除。
 * 脚本不直接渲染，只通过 register 交出组件选项；模板来自接口返回的 structure.template。
 * 宿主注册 setParamsChangeHandler 后，模块参数变化经此回传，用于写回 hash 等宿主状态。
 */
( function () {
	'use strict';

	/*
	 * components：脚本 register 进来的组件选项，按模块路径索引。
	 * templates：接口返回的模板，按 modulePath 索引，供模块脚本取用。
	 * loading：资源去重（按 scriptUrl/styleUrl）与在途模块加载去重（按路径|params），值为对应 Promise。
	 * instances：当前存活的挂载实例，用于重复挂载时销毁同容器旧实例、容器移除时回收。
	 */
	const components = Object.create( null );
	const templates  = Object.create( null );
	const loading    = Object.create( null );
	const instances  = new Set();

	let paramsChangeHandler = null;

	/*
	 * 宿主页面可注册参数变化处理器（面板用它把筛选写回 hash）。
	 * 未注册时模块自己按本地筛选重查，因此同一模块在普通页面或弹窗里照常工作。
	 */
	function setParamsChangeHandler( handler ) {
		paramsChangeHandler = typeof handler === 'function' ? handler : null;
	}

	/*
	 * 从当前脚本 URL 反推模块路径，脚本不必自己写 modulePath：
	 *   /src/Api/Module/Overview/script.js          -> overview
	 *   /src/Api/Module/Common/Nested/script.js     -> common/nested
	 *   /themes/default/Api/Module/Demo/script.js   -> extra/demo
	 * 以 /Api/Module/ 为锚点，取到 /script.js 为止，每段 PascalCase 转小写短横线，
	 * 路径含 /themes/ 时加 extra/ 前缀。脚本路径由 ModuleApi 按类名推导，
	 * 所以这里得到的 modulePath 与后端类、请求路径天然一致，不需要在各处重复声明。
	 * 锚点用小写串匹配以容忍 URL 大小写写法差异，切片仍用原串以保留目录段的 PascalCase。
	 * register 必须是脚本顶层同步调用：document.currentScript 只在执行期间有效。
	 */
	function resolveModulePath() {
		const currentScript = document.currentScript;

		if ( ! currentScript || ! currentScript.src ) {
			return '';
		}

		const lowerScriptUrl = currentScript.src.toLowerCase();
		const pathMarker = '/api/module/';
		const markerAt   = lowerScriptUrl.indexOf( pathMarker );

		if ( markerAt < 0 ) {
			return '';
		}

		// 先剥掉缓存版本查询串（?v=...），再做路径后缀匹配。
		const scriptPath = currentScript.src.split( '?' )[ 0 ];
		const pathTail   = scriptPath.slice( markerAt + pathMarker.length ).replace( /\/script\.js$/i, '' );
		const pathSegments = pathTail.split( '/' ).filter( Boolean ).map( function ( segment ) {
			return segment.replace( /([a-z0-9])([A-Z])/g, '$1-$2' ).toLowerCase();
		} );

		if ( lowerScriptUrl.indexOf( '/themes/' ) >= 0 ) {
			pathSegments.unshift( 'extra' );
		}

		return pathSegments.join( '/' );
	}

	/*
	 * 模块脚本通过动态 <script> 加载，执行结果不返回给加载器，
	 * register 是脚本把组件选项交给挂载层的入口：脚本执行时登记，loadModuleResources() 加载完后取用。
	 * modulePath 由 resolveModulePath() 从脚本路径反推，模板由接口返回、loadModuleResources() 写入 templates，
	 * 脚本既不用写 modulePath 也不用写 template；只有组件自带 template 时才保留。
	 */
	function register( componentOptions ) {
		const modulePath = resolveModulePath();

		if ( modulePath === '' || ! componentOptions ) {
			return;
		}

		// 同一路径重复注册时保留首次实现，避免后加载脚本静默顶替正在使用的组件。
		if ( Object.prototype.hasOwnProperty.call( components, modulePath ) ) {
			console.warn( 'Module already registered: ' + modulePath );
			return;
		}

		if ( typeof componentOptions.template !== 'string' ) {
			componentOptions.template = getModuleTemplate( modulePath );
		}

		components[ modulePath ] = componentOptions;
	}

	function getModuleTemplate( modulePath ) {
		return typeof templates[ modulePath ] === 'string' ? templates[ modulePath ] : '';
	}

	/*
	 * 资源按 URL 去重：同一地址只插入一次 DOM，后来者复用同一个 Promise。
	 * 失败的 Promise 会从 loading 移除，下次挂载可重新加载。
	 * deps 由 loadModuleResources 串行加载，主脚本与样式并行加载。
	 */
	function loadScript( scriptUrl ) {
		if ( loading[ scriptUrl ] ) {
			return loading[ scriptUrl ];
		}

		loading[ scriptUrl ] = new Promise( function ( resolve, reject ) {
			const script = document.createElement( 'script' );

			script.src     = scriptUrl;
			script.async   = false;
			script.onload  = resolve;
			script.onerror = function () {
				delete loading[ scriptUrl ];
				reject( new Error( 'Failed to load script: ' + scriptUrl ) );
			};

			document.head.appendChild( script );
		} );

		return loading[ scriptUrl ];
	}

	function loadStyle( styleUrl ) {
		if ( loading[ styleUrl ] ) {
			return loading[ styleUrl ];
		}

		loading[ styleUrl ] = new Promise( function ( resolve, reject ) {
			const styleLink = document.createElement( 'link' );

			styleLink.rel     = 'stylesheet';
			styleLink.href    = styleUrl;
			styleLink.onload  = resolve;
			styleLink.onerror = function () {
				delete loading[ styleUrl ];
				reject( new Error( 'Failed to load style: ' + styleUrl ) );
			};

			document.head.appendChild( styleLink );
		} );

		return loading[ styleUrl ];
	}

	/*
	 * 路径是分层路径（如 extra/common/nested），斜杠是分隔符，
	 * 必须按段编码。整体 encodeURIComponent 会把斜杠变成 %2F，后端当单段而 404。
	 * 路径首段 extra 表示主题模块，请求时把 extra 提到类型段之前。
	 */
	function requestModule( modulePath, params ) {
		const pathSegments = String( modulePath || '' ).split( '/' ).map( function ( segment ) {
			return encodeURIComponent( segment );
		} );

		let apiPath = 'module/';

		if ( pathSegments[0] === 'extra' ) {
			pathSegments.shift();
			apiPath = 'extra/module/';
		}

		return window.WKR_API.request( apiPath + pathSegments.join( '/' ), params || {} );
	}

	/*
	 * 模块加载全流程，按路径|params 去重，同一个 Promise 供并发挂载复用：
	 * 请求模块结构 → 存模板、数据 → 串行加载 deps（deps 脚本可能 register 组件）
	 * → 并行加载主脚本与样式 → 汇总模板、数据、已 register 的组件。
	 * 数据只在本次调用闭包里传递，不进全局表，随 Promise 结束被回收。
	 * 请求结束后从 loading 移除：它只做在途去重，不缓存结果；下次挂载重新请求。
	 */
	function loadModuleResources( modulePath, params ) {
		const loadingKey = modulePath + '|' + JSON.stringify( params || {} );

		if ( loading[ loadingKey ] ) {
			return loading[ loadingKey ];
		}

		let moduleData = {};

		loading[ loadingKey ] = requestModule( modulePath, params )
			.then( function ( responseData ) {
				const structure = ( responseData && responseData.structure ) || {};
				const assets    = ( responseData && responseData.assets ) || {};

				// 模板按 modulePath 留存供脚本取用；数据留在闭包，不进全局表。
				templates[ modulePath ] = typeof structure.template === 'string' ? structure.template : '';
				moduleData       = structure.data && typeof structure.data === 'object' ? structure.data : {};

				const dependencies = Array.isArray( assets.deps ) ? assets.deps : [];

				return dependencies.reduce( function ( promiseChain, dependencyUrl ) {
					return promiseChain.then( function () {
						return loadScript( dependencyUrl );
					} );
				}, Promise.resolve() ).then( function () {
					return assets;
				} );
			} )
			.then( function ( assets ) {
				const scriptPromise = typeof assets.script === 'string' && assets.script !== ''
					? loadScript( assets.script )
					: Promise.resolve( null );
				const stylePromise  = typeof assets.style === 'string' && assets.style !== ''
					? loadStyle( assets.style )
					: Promise.resolve( null );

				return Promise.all( [ scriptPromise, stylePromise ] );
			} )
			.then( function () {
				return {
					template: getModuleTemplate( modulePath ),
					moduleData: moduleData,
					component: components[ modulePath ] || null,
				};
			} )
			.finally( function () {
				delete loading[ loadingKey ];
			} );

		return loading[ loadingKey ];
	}

	/*
	 * 销毁一个实例：移出注册表、断开容器移除观察、卸载 Vue、删除挂载节点。
	 * 重复调用安全（实例已不在集合里就直接返回）。
	 */
	function disposeInstance( instanceHandle ) {
		if ( ! instances.has( instanceHandle ) ) {
			return;
		}

		instances.delete( instanceHandle );

		instanceHandle.app.unmount();

		if ( instanceHandle.host.parentNode ) {
			instanceHandle.host.parentNode.removeChild( instanceHandle.host );
		}
	}

	/*
	 * MutationObserver 的回调：宿主节点被外部 DOM 操作移除后回收实例，
	 * 避免路由切换或容器销毁后残留 Vue 实例。isConnected 为假即视为已移除。
	 */
	function observeInstances() {
		instances.forEach( function ( instanceHandle ) {
			if ( ! instanceHandle.host.isConnected ) {
				disposeInstance( instanceHandle );
			}
		} );
	}

	let removalObserver = null;

	function watchContainerRemoval() {
		if ( removalObserver || typeof MutationObserver === 'undefined' ) {
			return;
		}

		removalObserver = new MutationObserver( observeInstances );
		removalObserver.observe( document.body, { childList: true, subtree: true } );
	}

	/*
	 * 把模块挂到任意容器：容器里的旧模块先销毁，再创建独立实例。
	 * 返回的 moduleHandle 可主动 refresh / setParams / unmount，供弹窗与宿主页面使用。
	 */
	async function renderModule( container, modulePath, params ) {
		const containerEl = typeof container === 'string' ? document.querySelector( container ) : container;

		if ( ! containerEl || typeof modulePath !== 'string' || modulePath === '' ) {
			throw new Error( 'Invalid module container or module path' );
		}

		const loadedModule = await loadModuleResources( modulePath, params );

		if ( ! loadedModule.component ) {
			throw new Error( 'Module component not registered: ' + modulePath );
		}

		const moduleState = Vue.reactive( {
			params: Object.assign( {}, params || {} ),
			revision: 1,
			moduleData: loadedModule.moduleData || {},
		} );

		const moduleHandle = { modulePath, container: containerEl, state: moduleState, app: null, host: null };

		moduleHandle.app = Vue.createApp( {
			render() {
				const componentProps = {
					params: moduleState.params,
					revision: moduleState.revision,
					moduleData: moduleState.moduleData,
				};

				if ( paramsChangeHandler ) {
					componentProps.onParamsChange = function ( moduleParams ) {
						paramsChangeHandler( modulePath, moduleParams );
					};
				}

				return Vue.h( loadedModule.component, componentProps );
			},
		} );

		instances.forEach( function ( instanceHandle ) {
			if ( instanceHandle.container === containerEl ) {
				disposeInstance( instanceHandle );
			}
		} );

		moduleHandle.host = document.createElement( 'div' );
		moduleHandle.host.className = 'wkr-module';
		moduleHandle.host.setAttribute( 'data-module', modulePath );
		containerEl.appendChild( moduleHandle.host );
		moduleHandle.app.mount( moduleHandle.host );

		/*
		 * moduleHandle 是调用方持有的操控句柄：
		 * refresh / setParams 自增 revision 驱动模块重查（setParams 先改参数）；
		 * unmount 主动销毁。revision 与 params 都通过 props 传入组件。
		 */
		moduleHandle.refresh = function () {
			moduleState.revision += 1;
		};

		moduleHandle.setParams = function ( params ) {
			moduleState.params = Object.assign( {}, params || {} );
			moduleState.revision += 1;
		};

		moduleHandle.unmount = function () {
			disposeInstance( moduleHandle );
		};

		instances.add( moduleHandle );
		watchContainerRemoval();

		return moduleHandle;
	}

	function buildModalMarkup() {
		return '<div class="modal" id="wkr-module-modal">' +
			'<div class="modal-background"></div>' +
			'<div class="modal-content"><div class="box modal-entry"></div></div>' +
			'<button class="modal-close is-large" aria-label="Close"></button>' +
			'</div>';
	}

	async function openModal( modulePath, params ) {
		let modalRoot = document.querySelector( '#wkr-module-modal' );

		if ( ! modalRoot ) {
			document.body.insertAdjacentHTML( 'beforeend', buildModalMarkup() );
			modalRoot = document.querySelector( '#wkr-module-modal' );
		}

		modalRoot.classList.add( 'is-active' );

		const modalEntry = modalRoot.querySelector( '.modal-entry' );

		let moduleHandle;

		try {
			moduleHandle = await renderModule( modalEntry, modulePath, params );
		} catch ( error ) {
			modalRoot.classList.remove( 'is-active' );
			throw error;
		}

		const closeModal = function () {
			modalRoot.classList.remove( 'is-active' );
			moduleHandle.unmount();
		};

		modalRoot.querySelector( '.modal-background' ).addEventListener( 'click', closeModal, { once: true } );
		modalRoot.querySelector( '.modal-close' ).addEventListener( 'click', closeModal, { once: true } );

		return moduleHandle;
	}

	window.WKR_MODULES = {
		setParamsChangeHandler: setParamsChangeHandler,
		register: register,
		getModuleTemplate: getModuleTemplate,
		render: renderModule,
		openModal: openModal,
	};

} )();
