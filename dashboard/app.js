/*
 * 管理面板外壳：只负责菜单、hash 路由、登录与模块容器。
 *
 * 菜单由外壳声明，模块按菜单 id 指定的路径交给公共的 WKR_MODULES 挂载；模块加载、依赖、
 * 模板与实例生命周期全在公共层，本文件不自己加载脚本或渲染模块组件。
 *
 * 导航流程：hash 是唯一状态源 → hashchange 触发 syncRoute() → 模块路径变了就
 * loadCurrent() 重新挂载，路径相同只改参数则调用 handle.setParams() → 组件内
 * revision 变化触发重查。hash 未指定模块时加载菜单首项；指定不存在的模块时
 * 由模块接口报错并展示，不回退到默认模块。loadCurrent 用 loadSeq + loadChain
 * 串行化并跳过过期请求，避免快速切换时旧挂载销毁新挂载。登录走 WKR_API，成功后整页刷新。
 */
( function () {
	'use strict';

	const menu            = Array.isArray( window.WKR_ADMIN_MENU ) ? window.WKR_ADMIN_MENU : [];
	const mobileQuery     = window.matchMedia( '(max-width: 1024px)' );
	const menuModulePaths = [];

	function collectMenuModulePaths( items ) {
		items.forEach( function ( item ) {
			if ( ! item || typeof item !== 'object' ) {
				return;
			}

			if ( item.id ) {
				menuModulePaths.push( item.id );
			}

			if ( Array.isArray( item.children ) ) {
				collectMenuModulePaths( item.children );
			}
		} );
	}

	collectMenuModulePaths( menu );

	let activeModulePath = '';
	let moduleHandle     = null;
	let loadSeq          = 0;
	let loadChain        = Promise.resolve();

	function request( path, params, options ) {
		return window.WKR_API.request( path, params, options );
	}

	function parseHash() {
		const raw = window.location.hash.slice( 1 );

		if ( raw === '' ) {
			return { module: '', params: {} };
		}

		const query  = new URLSearchParams( raw );
		const plain  = raw.split( '&' )[ 0 ].split( '=' )[ 0 ];
		let module   = query.get( 'module' ) || '';

		if ( module === '' && menuModulePaths.indexOf( plain ) >= 0 ) {
			module = plain;
		}

		const params = {};

		query.forEach( function ( value, key ) {
			if ( key !== 'module' && value !== '' ) {
				params[ key ] = value;
			}
		} );

		return { module: module, params: params };
	}

	function setParams( patch ) {
		const parsed     = parseHash();
		const modulePath = parsed.module || activeModulePath;
		const query      = new URLSearchParams();

		if ( modulePath ) {
			query.set( 'module', modulePath );
		}

		Object.keys( parsed.params ).forEach( function ( key ) {
			query.set( key, parsed.params[ key ] );
		} );

		Object.keys( patch || {} ).forEach( function ( key ) {
			const value = patch[ key ];

			if ( value === '' || value === null || value === undefined ) {
				query.delete( key );
				return;
			}

			query.set( key, String( value ) );
		} );

		const next = query.toString();

		if ( next === window.location.hash.slice( 1 ) ) {
			refresh();
			return;
		}

		window.location.hash = '#' + next;
	}

	function refresh() {
		if ( moduleHandle ) {
			moduleHandle.refresh();
			return;
		}

		window.dispatchEvent( new CustomEvent( 'wkr:refresh' ) );
	}

	const initial           = parseHash();
	const initialModulePath = initial.module === '' ? ( menuModulePaths[ 0 ] || '' ) : initial.module;

	activeModulePath = initialModulePath;

	window.WKR_MODULES.configure( { base: '/api' } );

	const app = Vue.createApp( {
		data() {
			return {
				menu: menu,
				route: window.WKR_ADMIN_ROUTE || {},
				locale: window.WKR_ADMIN_LOCALE || 'zh_CN',
				locales: Array.isArray( window.WKR_ADMIN_LOCALES ) ? window.WKR_ADMIN_LOCALES : [],
				current: initialModulePath,
				params: initial.params,
				loading: false,
				error: '',
				loggedIn: window.WKR_ADMIN_LOGGED_IN === true,
				loginForm: { username: '', password: '' },
				loginBusy: false,
				loginError: '',
				mobile: mobileQuery.matches,
				sidebarOpen: ! mobileQuery.matches,
			};
		},
		computed: {
			groups() {
				const grouped = new Map();

				this.menu.forEach( function ( item ) {
					const name = item.group || '';

					if ( ! grouped.has( name ) ) {
						grouped.set( name, [] );
					}

					grouped.get( name ).push( item );
				} );

				return Array.from( grouped, function ( entry ) {
					return { name: entry[ 0 ], items: entry[ 1 ] };
				} );
			},
		},
		methods: {
			switchLocale( value ) {
				if ( ! value || value === this.locale ) {
					return;
				}

				const maxAge = 3600 * 24 * 365;

				document.cookie = 'wkr_lang=' + encodeURIComponent( value ) + '; path=/; max-age=' + maxAge + '; samesite=Lax';
				this.locale = value;

				const url = new URL( window.location.href );

				url.searchParams.set( 'lang', value );
				window.location.assign( url.href );
			},
			loadCurrent() {
				const host = this.$refs.moduleHost;

				if ( ! host || this.current === '' ) {
					return Promise.resolve();
				}

				const seq        = ++loadSeq;
				const modulePath = this.current;
				const params     = Object.assign( {}, this.params );

				// 挂载串行化：排队期间若已有更新的请求，本次直接跳过，不发起 render。
				// render 内部会 dispose 同容器旧实例，若让过期请求完成会销毁新挂载的实例。
				loadChain = loadChain.then( async () => {
					if ( seq !== loadSeq ) {
						return;
					}

					this.loading = true;
					this.error   = '';

					try {
						moduleHandle = await window.WKR_MODULES.render( host, modulePath, params );
					} catch ( e ) {
						if ( seq !== loadSeq ) {
							return;
						}

						// 加载失败时清掉旧实例，避免继续显示上一个模块的内容。
						if ( moduleHandle ) {
							moduleHandle.unmount();
							moduleHandle = null;
						}

						this.error = e.message;
					} finally {
						if ( seq === loadSeq ) {
							this.loading = false;
						}
					}
				} );

				return loadChain;
			},
			syncRoute() {
				const parsed     = parseHash();
				const modulePath = parsed.module === '' ? ( menuModulePaths[ 0 ] || '' ) : parsed.module;

				if ( modulePath !== this.current || ! moduleHandle ) {
					this.current     = modulePath;
					this.params      = parsed.params;
					activeModulePath = modulePath;
					this.loadCurrent();
					return;
				}

				this.params = parsed.params;
				moduleHandle.setParams( parsed.params );
			},
			iconFor( item ) {
				return item.icon ? 'fa-' + item.icon : 'fa-file-lines';
			},
			isActive( id ) {
				return id === this.current;
			},
			hrefFor( id ) {
				return '#module=' + id;
			},
			openSidebar() {
				if ( this.mobile ) {
					this.sidebarOpen = true;
				}
			},
			closeSidebar() {
				if ( this.mobile ) {
					this.sidebarOpen = false;
				}
			},
			async submitLogin() {
				this.loginBusy  = true;
				this.loginError = '';

				try {
					await window.WKR_API.login( this.loginForm.username, this.loginForm.password );
					window.location.reload();
				} catch ( e ) {
					this.loginError = e.message;
				} finally {
					this.loginBusy = false;
				}
			},
			async logout() {
				await window.WKR_API.logout();
				window.location.reload();
			},
			onBreakpoint( event ) {
				this.mobile      = event.matches;
				this.sidebarOpen = ! event.matches;
			},
		},
		mounted() {
			window.addEventListener( 'hashchange', this.syncRoute );
			mobileQuery.addEventListener( 'change', this.onBreakpoint );
			this.loadCurrent();
		},
		unmounted() {
			window.removeEventListener( 'hashchange', this.syncRoute );
			mobileQuery.removeEventListener( 'change', this.onBreakpoint );
		},
	} );

	window.WKR_ADMIN = {
		register: window.WKR_MODULES.register,
		getModuleTemplate: window.WKR_MODULES.getModuleTemplate,
		listModule: null,
		request: request,
		setParams: setParams,
		formatDate( value ) {
			return value ? String( value ).slice( 0, 16 ) : '-';
		},
		refresh: refresh,
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			app.mount( '#admin-app' );
		} );
	} else {
		app.mount( '#admin-app' );
	}
} )();
