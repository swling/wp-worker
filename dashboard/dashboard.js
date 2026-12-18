/*
 * 管理面板外壳：布局与历史版本一致（顶栏 + 分组侧栏 + 抽屉 + 内容挂载区），
 * 但登录不再是内联表单——它是普通模块 /api/module/login，未登录时与常规模块一样挂进 moduleHost
 * （current='login'），顶栏（含语言切换）因此常驻；同一份登录模块也能在弹窗等任意容器复用。
 * 前端挂载统一走插件式全局函数 wkr_ajax_embed(container, modulePath, params, signal) ——
 * 后端返 {type:'html', structure: '<div>...</div><script>...</script>', request_url},
 * wkr_ajax_embed 请求 /api/{path} → wkr_inner_html 塞进容器并重执行内联 <script>，
 * 模块自携的 <script> 调 wkr_mount_vue 挂载；容器被覆盖、旧节点摘除时 MutationObserver 自动 unmount，
 * 避免反复切换泄漏旧实例。外壳只把 hashchange 当「模块切换」处理：模块未变时不重挂（见 syncRoute），
 * 筛选/分页等参数同步交给已挂载模块自己照插件机制处理；post-form 模块按插件同款例外不参与去重，
 * 任何 hash 变化都重新 embed，以便服务端按新 type 重选表单模板。
 *
 * 稳健性三条（本轮加固）：
 * - 每次加载前 beginLoad 取消上一轮在途请求（AbortSignal 透传给 wkr_ajax_embed），公共层再为每个
 *   请求加默认超时，杜绝接口挂起把面板卡在 loading；被取消/超时的过期结果一律按 loadSeq 丢弃。
 * - 会话失效集中处理：公共层任一请求拿到 401 广播 wkr:unauthorized，外壳 onUnauthorized 统一退回
 *   登录态并清当前模块，不再每个模块各吞错误；但该退回只在「已登录时失效」生效——未登录时登录模块
 *   自身因密码错误收到的 401 不算会话过期，不重挂、由模块显示后端错误；用户主动登出走 then(reload, reload)。
 * - 错误单一来源：wkr_ajax_embed 失败只清空容器并记录 wkr_embed_last_error，错误框由外壳渲染一份，
 *   不再公共层与外壳各画一份重复错误。
 *
 * 与历史外壳一致的部分：
 * - 参数从单一 dashboard_data 读取：menus / route / locale / locales / loggedIn / module / query / base。
 * - 菜单按 group 字段分组渲染，isActive 用 item.id 匹配 current，navigate 写 #module=xxx（重复点当前项则刷新）。
 * - 移动端抽屉、语言切换、logout 逻辑同历史；登录不再由外壳持有表单态，改挂 /api/module/login 模块。
 *
 * 与插件机制一致的部分（照搬 dashboard.vue 的 mounted / load_module_from_hash / navigate / hasMenuForModule）：
 * - 不预加载模块脚本、不维护注册表、不做 listModule/openModal —— 模块 HTML 自携内容。
 * - GET ?module= 深链优先：mounted 直接以整串 GET 作参数 embed 该模块且不挂 hash 路由（query_module 分支）。
 * - hasMenuForModule：query_module 进入时隐藏侧栏、内容区加 single 类全宽居中。
 * - hash 是唯一状态源。外壳 parseHash 走共享 wkr_get_hash_params()；模块切换才重新 embed，
 *   同模块的参数变化由模块自身订阅 hashchange、读 wkr_get_hash_params() 合并 module_data 原地刷新，
 *   改筛选则调 wkr_update_url_hash() 写回；例外是 post-form：模板由服务端按 type 选，照搬插件
 *   dashboard.vue 对 post_form 的例外，其 hash 变化一律重新 embed，因此外壳守卫对它不生效。
 */
( function () {
	'use strict';

	// 单一数据源对象，由 index.php 内联脚本先声明为 const dashboard_data（对齐插件 build()）。
	const dashboardData = typeof dashboard_data !== 'undefined' ? dashboard_data : {};

	const menu            = Array.isArray( dashboardData.menus ) ? dashboardData.menus : [];
	const mobileQuery     = window.matchMedia( '(max-width: 1024px)' );
	const menuModulePaths = [];

	function collectMenuModulePaths( menuItems ) {
		menuItems.forEach( function ( menuItem ) {
			if ( ! menuItem || typeof menuItem !== 'object' ) {
				return;
			}
			if ( menuItem.id ) {
				menuModulePaths.push( menuItem.id );
			}
			if ( Array.isArray( menuItem.children ) ) {
				collectMenuModulePaths( menuItem.children );
			}
		} );
	}

	collectMenuModulePaths( menu );

	let loadSeq   = 0;
	let loadChain = Promise.resolve();

	// 当前在途模块请求的取消控制器：新一轮加载先 abort 上一轮，避免切模块时旧请求继续占链。
	let activeController = null;

	// 读 hash：统一走共享的 wkr_get_hash_params()，对齐插件 load_module_from_hash；不再各写一套解析。
	function parseHash() {
		const hashObj    = wkr_get_hash_params();
		const modulePath = hashObj.module || '';
		const params     = Object.assign( {}, hashObj );
		delete params.module;

		return { module: modulePath, params: params };
	}

	const initial         = parseHash();
	const LOGIN_MODULE    = 'login';
	// 表单模板由服务端按 hash 的 type 选，照搬插件 dashboard.vue 对 post_form 的去重例外：
	// 该模块的 hash 变化一律重新 embed，新实例读入新 type，避免旧模板接新类型数据。
	const POST_FORM_MODULE = 'post/post-form';

	const initialLoggedIn = dashboardData.loggedIn === true;

	// 首屏挂载哪个模块：未登录用 login；已登录优先 hash 的 module，否则菜单第一项。
	let initialModulePath = '';

	if ( ! initialLoggedIn ) {
		initialModulePath = LOGIN_MODULE;
	} else if ( initial.module !== '' ) {
		initialModulePath = initial.module;
	} else {
		initialModulePath = menuModulePaths[ 0 ] || '';
	}

	const app = Vue.createApp( {
		data: function () {
			return {
				menu: menu,
				route: dashboardData.route || {},
				locale: dashboardData.locale || 'zh_CN',
				locales: Array.isArray( dashboardData.locales ) ? dashboardData.locales : [],
				current: initialModulePath,
				params: initial.params,
				queryModule: dashboardData.module || '',
				query: dashboardData.query || {},
				loading: false,
				error: '',
				loggedIn: initialLoggedIn,
				logoutBusy: false,
				mobile: mobileQuery.matches,
				sidebarOpen: ! mobileQuery.matches,
			};
		},
		computed: {
			groups: function () {
				const groupedMenu = new Map();

				this.menu.forEach( function ( menuItem ) {
					const groupName = menuItem.group || '';

					if ( ! groupedMenu.has( groupName ) ) {
						groupedMenu.set( groupName, [] );
					}
					groupedMenu.get( groupName ).push( menuItem );
				} );

				return Array.from( groupedMenu, function ( groupItem ) {
					return { name: groupItem[ 0 ], items: groupItem[ 1 ] };
				} );
			},
			hasMenuForModule: function () {
				// A4：GET ?module 深链进入时隐藏侧栏、内容全宽居中（对齐插件 hasMenuForModule）
				return ! this.queryModule;
			},
		},
		methods: {
			switchLocale: function ( localeValue ) {
				if ( ! localeValue || localeValue === this.locale ) {
					return;
				}

				const maxAge = 3600 * 24 * 365;

				document.cookie = 'wkr_lang=' + encodeURIComponent( localeValue ) + '; path=/; max-age=' + maxAge + '; samesite=Lax';
				this.locale = localeValue;

				const url = new URL( window.location.href );
				url.searchParams.set( 'lang', localeValue );
				window.location.assign( url.href );
			},
			// 开启新一轮加载：取消上一轮在途请求，生成新的 AbortSignal 供本次 embed 透传。
			beginLoad: function () {
				if ( activeController ) {
					activeController.abort();
				}

				activeController = new AbortController();

				return activeController;
			},
			loadCurrent: function () {
				const moduleHost = this.$refs.moduleHost;

				if ( ! moduleHost || this.current === '' ) {
					return Promise.resolve();
				}

				const loadSequence = ++loadSeq;
				const modulePath   = this.current;
				const params       = Object.assign( {}, this.params );
				const signal       = activeController ? activeController.signal : null;

				// 挂载串行化：hash 快速切换时丢弃过期请求，避免旧挂载盖新内容。
				// wkr_ajax_embed 每次都重塞 innerHTML 并执行内联 <script>，故不需要 handle.unmount/setParams；
				// 切模块的取消由 beginLoad 负责，被 abort 的请求在 embed 内按失败收尾、此处再按过期丢弃。
				loadChain = loadChain.then( async function () {
					if ( loadSequence !== loadSeq ) {
						return;
					}

					this.loading = true;
					this.error   = '';

					let ok = false;

					try {
						ok = await wkr_ajax_embed( moduleHost, modulePath, params, signal );
					} catch ( error ) {
						// 意外异常（正常失败已被 embed 吞成 false）：过期则整体丢弃，否则透出信息。
						if ( loadSequence !== loadSeq ) {
							return;
						}
						this.error   = ( error && error.message ) || String( error );
						this.loading = false;
						return;
					}

					// await 之后必须重新判定仍是最新一次加载，被取代的直接丢弃，绝不回写旧结果/旧错误。
					if ( loadSequence !== loadSeq ) {
						return;
					}

					this.error   = ok ? '' : ( wkr_embed_last_error || '' );
					this.loading = false;
				}.bind( this ) );

				return loadChain;
			},
			syncRoute: function () {
				const parsedHash = parseHash();
				const modulePath = parsedHash.module === '' ? ( menuModulePaths[ 0 ] || '' ) : parsedHash.module;

				// 照搬插件 load_module_from_hash 的守卫：模块未变（只是筛选/分页参数变了）直接 return，
				// 参数同步由已挂载模块自身订阅 hashchange 处理，避免自触发重挂死循环。
				// 例外同插件的 post_form：表单模板按 type 由服务端选，其 hash 变化一律重新 embed。
				if ( modulePath === this.current && modulePath !== POST_FORM_MODULE ) {
					return;
				}

				this.beginLoad();
				this.current = modulePath;
				this.params  = parsedHash.params;
				this.loadCurrent();
			},
			iconFor: function ( menuItem ) {
				return menuItem.icon ? 'fa-' + menuItem.icon : 'fa-file-lines';
			},
			isActive: function ( id ) {
				return id === this.current;
			},
			navigate: function ( item ) {
				if ( this.mobile ) {
					this.sidebarOpen = false;
				}

				const target = item.id || '';

				// A5：重复点击当前模块也刷新——hash 不变不会触发 hashchange，需手动重新 embed（对齐插件 navigate）
				if ( target !== '' && target === this.current ) {
					this.beginLoad();
					this.loadCurrent();
				}

				if ( target !== '' ) {
					window.location.hash = decodeURIComponent( new URLSearchParams( { module: target } ).toString() );
				} else {
					window.location.hash = '';
				}
			},
			openSidebar: function () {
				if ( this.mobile ) {
					this.sidebarOpen = true;
				}
			},
			closeSidebar: function () {
				if ( this.mobile ) {
					this.sidebarOpen = false;
				}
			},
			logout: function () {
				if ( this.logoutBusy ) {
					return;
				}

				this.logoutBusy = true;

				// 无论服务端登出是否成功，本地一律结束会话并刷新；用 then(onFulfilled, onRejected)
				// 而非 try/finally，使登出自身的 401 不会触发 wkr:unauthorized 监听器与本跳转互相打架。
				const reload = function () {
					window.location.reload();
				};

				wkr_logout().then( reload, reload );
			},
			// 登录模块成功后广播 wkr:logged-in：面板需要服务端重出 loggedIn 与菜单，整页刷新接管。
			// 弹窗等其它宿主可自行监听该事件做关闭/局部刷新，互不影响。
			onLoggedIn: function () {
				window.location.reload();
			},
			// 会话失效的集中处理：公共层任一请求 401 广播 wkr:unauthorized，这里统一退回登录态。
			// 但只处理「已登录时令牌失效」——未登录状态下提交登录，密码错误同样返回 401 并广播，
			// 那不是会话过期：若此处仍重挂登录模块，会把刚显示的「用户名或密码错误」抹掉、清空表单，
			// 表现为「无论输什么都像刷新」。故已登出时直接返回，让登录模块自己显示后端错误。
			onUnauthorized: function () {
				if ( ! this.loggedIn ) {
					return;
				}

				if ( activeController ) {
					activeController.abort();
					activeController = null;
				}

				// 退回未登录：把登录模块当作当前模块挂进同一 moduleHost（moduleHost 常驻，无需等 DOM 更新）。
				this.loggedIn     = false;
				this.current     = LOGIN_MODULE;
				this.params      = {};
				this.queryModule = '';
				this.error       = '';
				this.beginLoad();
				this.loadCurrent();
			},
			onBreakpoint: function ( event ) {
				this.mobile      = event.matches;
				this.sidebarOpen = ! event.matches;
			},
		},
		mounted: function () {
			// 会话失效集中处理：订阅公共层的 401 广播，hash 模式与 ?module 深链模式都要生效，
			// 因此注册放在 query_module 提前 return 之前。登录成功广播同理。
			window.addEventListener( 'wkr:unauthorized', this.onUnauthorized );
			window.addEventListener( 'wkr:logged-in', this.onLoggedIn );

			// 未登录：顶栏（含语言切换）照常渲染，只把登录模块当作当前模块挂进 moduleHost，
			// 且不挂 hash 路由（未登录无从切换其它模块）。登录成功后由 login.vue 整页刷新接管。
			if ( ! this.loggedIn ) {
				this.beginLoad();
				this.loadCurrent();

				return;
			}

			// A2：GET ?module 深链优先，整串 GET 作参数直接 embed，且不挂 hash 路由（对齐插件 mounted）
			if ( this.queryModule ) {
				this.current = this.queryModule;
				this.params  = this.query;
				this.beginLoad();
				this.loadCurrent();

				return;
			}

			window.addEventListener( 'hashchange', this.syncRoute );
			mobileQuery.addEventListener( 'change', this.onBreakpoint );
			this.beginLoad();
			this.loadCurrent();
		},
		unmounted: function () {
			window.removeEventListener( 'wkr:unauthorized', this.onUnauthorized );
			window.removeEventListener( 'wkr:logged-in', this.onLoggedIn );
			window.removeEventListener( 'hashchange', this.syncRoute );
			mobileQuery.removeEventListener( 'change', this.onBreakpoint );
		},
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			app.mount( '#admin-app' );
		} );
	} else {
		app.mount( '#admin-app' );
	}
} )();
