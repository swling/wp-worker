/**
 * 前端公共层：照搬插件 static/js/main.js 里「消费 module」的核心几个函数，
 * 只做本项目 HTTP 栈的最小适配（axios → fetch，wnd_ 前缀 → wkr_ 前缀）。
 *
 * 对外暴露方式与插件 main.js 完全同形：这些都是顶层全局函数（function wnd_request_api
 * 那种），靠 wkr_ 前缀做命名空间，不再额外包 IIFE、不收口到某个 window 对象。
 * 内部件（escapeHtml、API_BASE）也一律加 wkr_ 前缀，避免裸全局名和主题/其它脚本撞名。
 *
 * 核心是 wkr_ajax_embed：请求 /api/{path} → 后端返回 {type, structure, request_url}
 * → type=html 时把 structure（一段带内联 <script> 的 HTML 字符串）innerHTML 塞进容器
 * → 再用 wkr_inner_html 里「重建 <script> 并 append 触发执行」的手法让 Vue 建实例。
 * 模块脚本本身调用 wkr_mount_vue 收尾（创建实例 + 节点被摘除时自动 unmount），
 * 不是裸 Vue.createApp().mount()——后者在反复切换时会泄漏旧实例。
 * 插件的「Vue 模块」对外仍是 type=html，由后端 ModuleApiVue 把模板拼进 structure，前端无需区分。
 *
 * 与插件保持同名（换 wkr_ 前缀）的函数：
 * - wkr_request_api    ← wnd_request_api（api/param/method/headers + opts{signal,timeout}；
 *                        throw 模型：成功返回信封 data，失败抛带 status/code/errors 的错误，
 *                        支持超时与外部取消；401 先广播 wkr:unauthorized 再抛）
 * - wkr_query          ← wnd_query（GET，基址 wkr_query_api；路径首段 'extra/' 自动前置为 /api/extra/query）
 * - wkr_action         ← wnd_ajax_action（POST，基址 wkr_action_api；路径首段 'extra/' 自动前置为 /api/extra/action）
 * - wkr_upload_attachment ← wnd_upload_to_oss（统一签名动作取票据，浏览器按 PUT 直传 OSS；不感知存储后端）
 * - wkr_md5_file       ← _wnd_md5_file（spark-md5 分块摘要，腾讯 COS 签名必需）
 * - wkr_load_script / wkr_load_style ← wnd_load_script / wnd_load_style（按需加载裁剪库）
 * - wkr_inner_html     ← wnd_inner_html
 * - wkr_mount_vue      ← wnd_mount_vue（模块挂载 + 自动卸载，防反复切换泄漏）
 * - wkr_ajax_embed     ← wnd_ajax_embed（按 type 分发：html 塞 structure 字符串，form 交 wkr_render_form；
 *                        可传 signal 供切模块取消，失败只清空容器并记录 wkr_embed_last_error，错误框由外壳统一渲染；
 *                        嵌入前后经 wkr_transition_height 锁高度/过渡，消除内容替换的高度跳变）
 * - wkr_render_form    ← wnd_render_form（按需加载 form-builder.js 后才渲染，避免无表单页面背负渲染器）
 * - wkr_transition_height ← funTransitionHeight（逻辑一字照搬：无时长=钉住当前高度作起点，
 *                        带时长=过渡到新自然高度并保持钉住；模块异步长高由 .vue 的 updated()
 *                        自行再调，与插件各模块写法相同）
 * - wkr_get_hash_param ← wnd_get_hash_param
 * - wkr_get_hash_params← wnd_get_hash_params（外壳 parseHash 用）
 * - wkr_update_url_hash← wnd_update_url_hash（模块侧「改筛选→同步 URL」的写回入口）
 * 主题（extra 段）不再单列封装：wkr_query / wkr_action 直接识别路径首段 'extra/'，
 * 按 Router 约定把 extra 提到 type 之前（/api/extra/{type}/...），调用方只写 'extra/xxx'。
 *
 * 未搬的插件函数（本项目当前用不到，后续按需补）：
 * wnd_loading / wnd_modal_button 等。
 * 加载遮罩没有走 wnd_loading 的 JS 注入方式，而是外壳常驻标记 + CSS 类切换（见 dashboard.css）。
 */

// 项目全局数据由 wkr_head() 在 <head> 内联下发（对齐插件 wnd），前端只读，不再各脚本各取各的。
// 保留 wkr_ 前缀的旧变量名，供既有模块与主题脚本继续使用；值统一来自服务端。
var wkr_api_base   = wkr.apiBase;
var wkr_module_api = wkr.moduleApi;
var wkr_query_api  = wkr.queryApi;
var wkr_action_api = wkr.actionApi;

// 最近一次挂载失败原因：运行时状态，与插件裸全局 var 同风格。
var wkr_embed_last_error = '';

// 单请求默认超时（毫秒）：防止某个接口挂起把面板永久停在 loading。0 = 不限时。
var wkr_request_timeout = 20000;

// 高度过渡时长（毫秒），对齐插件 trs_time = 100。
var wkr_transition_time = 100;

// 会话失效的集中出口：任何请求拿到 401 都广播一次 wkr:unauthorized，
// 宿主页面（如面板外壳）订阅后统一退回登录态，避免每个模块各自吞掉再各画各的错误。
function wkr_broadcast_unauthorized() {
	if ( typeof window === 'undefined' || typeof window.dispatchEvent !== 'function' ) {
		return;
	}

	window.dispatchEvent( new CustomEvent( 'wkr:unauthorized' ) );
}

// 把一次失败响应组装成带准确信息的 Error：message 优先用后端 msg，再挂真实 HTTP 码、
// 业务错误码 error.code，以及 422 的字段级 errors（表单据此定位到具体输入）。
function wkr_create_api_error( response, responseBody ) {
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

// 把 API 错误对象转成可展示文本：422 的字段级 errors 优先，逐条拼接具体原因；
// 没有字段错误（如 400/401）时退回顶层 message。表单据此把后端给出的详细原因完整呈现。
function wkr_format_api_error( error ) {
	const errors  = error && error.errors && typeof error.errors === 'object' ? error.errors : {};
	const details = Object.keys( errors ).map( function ( key ) {
		return errors[ key ];
	} ).filter( function ( value ) {
		return typeof value === 'string' && value !== '';
	} );

	if ( details.length > 0 ) {
		return details.join( ' ' );
	}

	return ( error && error.message ) || 'Request failed';
}

// 请求核心：采用「抛出异常」模型——失败一律 throw，成功只返回信封里的 data（已拆壳）。
// 入参 (api, param, method, headers, opts)，opts = { signal, timeout }：
//   - signal：外部取消信号（如外壳切模块时 abort 上一轮在途请求）；
//   - timeout：超时毫秒，缺省取全局 wkr_request_timeout，0 表示不限时。
// POST 体走 JSON（本项目 option 等写接口需嵌套体 {option:{...}}，后端 Request::parseBody 的 json 分支解码）；
// GET 走查询串。fetch / response.json() 的异常（网络层失败、非 JSON 体）不吞，原样抛给调用方 try/catch。
//
// 成功/失败判据：HTTP 码与信封 status 双判（任一非 200/非 ok 即失败）；401 先广播 wkr:unauthorized 再抛，
// 凭证失效的跳转决策留给宿主页面，公共层只负责发信号与抛错。
async function wkr_request_api( url, params = {}, method = 'GET', headers = {}, opts = {} ) {
	const body    = params && typeof params === 'object' ? params : {};
	const query   = new URLSearchParams( body ).toString();
	const fullUrl = method === 'GET' && query ? url + '?' + query : url;

	// 超时与外部取消合成到同一个 AbortController：任一触发即中断本次 fetch。
	const controller = new AbortController();
	const timeoutMs  = opts.timeout === undefined ? wkr_request_timeout : opts.timeout;
	const external   = opts.signal;
	let timedOut     = false;
	let timer        = null;
	const relayAbort = function () {
		controller.abort();
	};

	if ( timeoutMs > 0 ) {
		timer = setTimeout( function () {
			timedOut = true;
			controller.abort();
		}, timeoutMs );
	}

	if ( external ) {
		if ( external.aborted ) {
			controller.abort();
		} else {
			external.addEventListener( 'abort', relayAbort );
		}
	}

	const fetchOptions = {
		method,
		credentials: 'same-origin',
		headers: Object.assign( { Accept: 'application/json' }, headers ),
		signal: controller.signal,
	};

	if ( method === 'POST' ) {
		fetchOptions.headers['Content-Type'] = 'application/json';
		fetchOptions.body = JSON.stringify( body );
	}

	try {
		const response     = await fetch( fullUrl, fetchOptions );

		// 凭证失效：先广播，供宿主页面统一退回登录态；随后照常抛错让本次加载结束。
		if ( response.status === 401 ) {
			wkr_broadcast_unauthorized();
		}

		const responseBody = await response.json();

		if ( response.status === 401 ) {
			throw wkr_create_api_error( response, responseBody );
		}

		if ( ! responseBody ) {
			throw new Error( 'Invalid response' );
		}

		// HTTP 码与信封 status 双判：任一非 200 即失败抛错。
		if ( ! response.ok || responseBody.status !== 200 ) {
			throw wkr_create_api_error( response, responseBody );
		}

		return responseBody.data;
	} catch ( error ) {
		// 超时触发的 abort 翻译成明确错误；外部主动取消（切模块）原样抛出，交由调用方按过期丢弃。
		if ( timedOut ) {
			throw new Error( 'Request timed out' );
		}

		throw error;
	} finally {
		if ( timer ) {
			clearTimeout( timer );
		}

		if ( external ) {
			external.removeEventListener( 'abort', relayAbort );
		}
	}
}

// 资源 URL 拼装：核心走各自基址（对齐插件 wnd_query_api / wnd_action_api）；
// 当调用方写 'extra/xxx' 表示主题资源。本项目 Router::buildClass 只把 /api 之后的
// 第一段 extra 当作主题标记，所以主题 URL 必须是 /api/extra/{type}/xxx，而非 /api/{type}/extra/xxx。
// 因此这里把 extra 提到 type 段之前——查询/动作各只留一套封装，不再单列 extra 基址与函数。
function wkr_resource_url( base, type, path ) {
	const extraPrefix = 'extra/';

	if ( 0 !== path.indexOf( extraPrefix ) ) {
		return base + '/' + path;
	}

	return wkr_api_base + '/extra/' + type + '/' + path.slice( extraPrefix.length );
}

// 查询封装：与插件 wnd_query 同形，GET。模块只写类型内相对路径（主题写 'extra/...'）。
// 成功返回信封里的 data，失败抛错。
async function wkr_query( query, params = {}, headers = {} ) {
	return wkr_request_api( wkr_resource_url( wkr_query_api, 'query', query ), params, 'GET', headers );
}

// 动作封装：与插件 wnd_ajax_action 同形，POST。主题动作同样只写 'extra/...'，失败一律抛。
async function wkr_action( action, params = {}, headers = {} ) {
	return wkr_request_api( wkr_resource_url( wkr_action_api, 'action', action ), params, 'POST', headers );
}

// 站点根网址的路径部分：子目录部署（如 https://site.example.com/blog）时返回 /blog，根部署返回空串。
function wkr_home_path() {
	const home = typeof wkr !== 'undefined' && wkr.homeUrl ? String( wkr.homeUrl ) : '';
	const match = /^(?:[a-z][a-z0-9+.-]*:)?\/\/[^/]*(\/.*)$/i.exec( home );

	return match ? match[1].replace( /\/+$/, '' ) : '';
}

// 静态资源 URL 解析：与服务端 AssetUrl::resolveUrl() 同规则，先补站点子目录前缀，命中 CDN 时再替换为 CDN 节点。
function wkr_asset_url( url ) {
	const cdn = typeof wkr !== 'undefined' && wkr.cdn ? wkr.cdn : {};
	const text = String( url );

	if ( ! text.startsWith( '/' ) || text.startsWith( '//' ) ) {
		return text;
	}

	const qIndex = text.indexOf( '?' );
	const path = qIndex === -1 ? text : text.slice( 0, qIndex );
	const suffix = qIndex === -1 ? '' : text.slice( qIndex );
	const siteUrl = wkr_home_path() + path + suffix;

	if ( ! cdn.enabled || ! cdn.url ) {
		return siteUrl;
	}

	return String( cdn.url ).replace( /\/+$/, '' ) + path + suffix;
}

// 静态资源版本戳：按 CDN 规则改写后取 wkr_head() 下发的版本号，第三方库更新缓存只改 WKR_VER。
function wkr_asset_version( url ) {
	const resolved = wkr_asset_url( url );
	const separator = resolved.indexOf( '?' ) === -1 ? '?' : '&';
	return resolved + separator + 'v=' + encodeURIComponent( wkr.ver || '0' );
}

// 按需加载脚本/样式：与插件 wnd_load_script / wnd_load_style 同形，Promise 化以便 await。
// cropper 与 spark-md5 只在图片上传真正用到时才从本站点 assets/lib 拉取，均带版本戳。
function wkr_load_script( src ) {
	return new Promise( ( resolve, reject ) => {
		const script = document.createElement( 'script' );
		script.src = wkr_asset_version( src );
		script.onload = () => resolve();
		script.onerror = () => reject( new Error( 'Failed to load script: ' + src ) );
		document.head.appendChild( script );
	} );
}

function wkr_load_style( href ) {
	return new Promise( ( resolve, reject ) => {
		const link = document.createElement( 'link' );
		link.rel = 'stylesheet';
		link.href = wkr_asset_version( href );
		link.onload = () => resolve();
		link.onerror = () => reject( new Error( 'Failed to load style: ' + href ) );
		document.head.appendChild( link );
	} );
}

// 分块计算文件 md5（2MB 一块），对齐插件 _wnd_md5_file：腾讯 COS 直传签名要求
// Content-MD5 参与签名头，缺省时签名与浏览器实际发送的头会对不上。
async function wkr_md5_file( file ) {
	if ( typeof SparkMD5 === 'undefined' ) {
		await wkr_load_script( '/assets/lib/spark-md5.min.js' );
	}

	return new Promise( ( resolve, reject ) => {
		const blobSlice = File.prototype.slice || File.prototype.mozSlice || File.prototype.webkitSlice;
		const chunkSize = 2097152;
		const chunkCount = Math.max( 1, Math.ceil( file.size / chunkSize ) );
		const spark = new SparkMD5.ArrayBuffer();
		const reader = new FileReader();
		let currentChunk = 0;

		reader.onload = ( event ) => {
			spark.append( event.target.result );
			currentChunk += 1;
			if ( currentChunk < chunkCount ) {
				readNextChunk();
			} else {
				resolve( spark.end() );
			}
		};
		reader.onerror = ( event ) => reject( event );

		function readNextChunk() {
			const start = currentChunk * chunkSize;
			const end = Math.min( start + chunkSize, file.size );
			reader.readAsArrayBuffer( blobSlice.call( file, start, end ) );
		}

		readNextChunk();
	} );
}

// 浏览器直传附件：先向统一签名动作取票据，再由浏览器按票据直传 OSS。
// 服务器不接触文件二进制；票据的 upload_url / headers 由存储后端决定，前端不感知具体后端。
// signData 支持 post_parent / meta_key / is_private，供表单把附件归属到文章或用户。
async function wkr_upload_attachment( file, signData = {} ) {
	const dotIndex = file.name.lastIndexOf( '.' );
	const extension = dotIndex > -1 ? file.name.slice( dotIndex + 1 ).toLowerCase() : '';
	const md5 = await wkr_md5_file( file );
	const ticket = await wkr_action( 'attachment/sign-upload', {
		extension: extension,
		mime_type: file.type || 'application/octet-stream',
		md5: md5,
		post_parent: Number( signData.post_parent || 0 ),
		meta_key: signData.meta_key || '',
		is_private: !!signData.is_private,
	} );

	const response = await fetch( ticket.upload_url, {
		method: 'PUT',
		headers: ticket.headers || {},
		body: file,
		credentials: 'omit',
	} );

	if ( ! response.ok ) {
		// 签名阶段已建附件记录；上传失败时清掉，避免留下孤立附件。清理失败不覆盖原始错误。
		try {
			await wkr_action( 'attachment/delete', { file_id: ticket.id } );
		} catch ( cleanupError ) {
			console.error( cleanupError );
		}
		throw new Error( 'Attachment upload failed (' + response.status + ')' );
	}

	return ticket;
}

// 与插件 wnd_inner_html 完全同形：innerHTML 塞入后，把节点里的 <script>
// 抽出来重新建 <script> append 到 body，让浏览器按顺序执行。这是插件的
// 「模块脚本随 HTML 落地、自动建 Vue 实例」的关键——本项目一字不改照搬。
function wkr_inner_html( container, html ) {
	const el = typeof container === 'object' ? container : document.querySelector( container );

	if ( ! el ) {
		return;
	}

	el.innerHTML = html;

	el.querySelectorAll( 'script' ).forEach( function ( oldScript ) {
		const newScript = document.createElement( 'script' );

		newScript.innerHTML = oldScript.innerHTML;

		const src = oldScript.getAttribute( 'src' );

		if ( src ) {
			newScript.setAttribute( 'src', src );
		}

		document.body.appendChild( newScript );
		document.body.removeChild( newScript );
	} );
}

// 照搬插件 funTransitionHeight（main.js:960），仅换 wkr_ 前缀、逻辑一字不动：
// - 不传 time：把容器钉在当前渲染高度，作为内容替换前的动画起点；
// - 传 time ：从钉住的起点平滑过渡到新内容的自然高度，结束后容器保持钉在该像素值（不解除）。
// 这是插件的完整高度方案：内容异步长高时，由模块自己的 .vue 在 updated() 里再调一次
// （插件 application-password/system-monitor 即如此），公共层不做跟高观察。
function wkr_transition_height( el, time ) {
	if ( typeof window.getComputedStyle === 'undefined' ) {
		return;
	}

	const height = window.getComputedStyle( el ).height;

	el.style.transition = 'none';
	el.style.height     = 'auto';

	const targetHeight = window.getComputedStyle( el ).height;

	el.style.height = height;
	void el.offsetWidth;

	if ( time ) {
		el.style.transition = 'height ' + time + 'ms';
	}

	el.style.height   = targetHeight;
	el.style.overflow = 'hidden';
}

// 与插件 wnd_mount_vue 一字同形：创建并挂载 Vue 实例，并保证「节点被移出 DOM 即自动卸载」。
// 反复切换模块时，wkr_inner_html 会用 innerHTML 覆盖容器、把上一个模块的根节点摘掉；
// 若模块只是 Vue.createApp().mount()，旧实例及其 watchers / setInterval / Chart 不会释放。
// 这里在挂载节点的父节点上挂 MutationObserver，节点一旦 !isConnected 就调用幂等 unmount 释放，
// 并顺带 disconnect observer。模块 .vue 一律用 wkr_mount_vue 收尾，不要自己 createApp().mount()。
function wkr_mount_vue( selector, options ) {
	const el = typeof selector === 'string' ? document.querySelector( selector ) : selector;

	if ( ! ( el instanceof Element ) || ! el.isConnected ) {
		return null;
	}

	// 创建并挂载 Vue 实例；把全局 wkr 注入模板上下文，模块按钮可直接读取 wkr.color。
	const app = Vue.createApp( options );
	app.config.globalProperties.wkr = wkr;
	app.mount( el );

	// 保存原始 unmount，统一处理 Vue 与 Observer 的销毁，且幂等（可能被多次触发）。
	const unmount = app.unmount.bind( app );
	app.unmount = function () {
		if ( app._wkr_unmounted ) {
			return;
		}
		app._wkr_unmounted = true;
		app._wkr_observer?.disconnect();
		app._wkr_observer = null;
		unmount();
	};

	// 监听挂载节点的父元素：节点被移除时自动销毁 Vue 实例。
	const observer = new MutationObserver( function () {
		if ( ! el.isConnected ) {
			console.log( '自动销毁 Module app 实例 from wkr.js' );
			app.unmount();
		}
	} );
	app._wkr_observer = observer;
	observer.observe( el.parentNode, { childList: true, subtree: true } );

	return app;
}

// 按需加载表单渲染器并渲染（对齐插件 wnd_render_form）。
// form-builder.js 自包含全部字段控件，不在 dashboard 静态加载；只有真正拿到 type=form 的模块时才拉。
// 真正的渲染函数挂成全局 _wkr_render_form，薄入口只在首次调用时加载脚本。
async function wkr_render_form( container, formJson ) {
	if ( typeof _wkr_render_form !== 'function' ) {
		await wkr_load_script( '/assets/form-builder.js' );
	}
	return _wkr_render_form( container, formJson );
}

// 与插件 wnd_ajax_embed 对齐：请求模块端点，成功就按 data.type 落地。
// modulePath 是模块短路径：核心 overview、主题 extra/demo。URL 经 wkr_resource_url 补 module 段并把
// extra/ 前置（核心 → /api/module/overview，主题 → /api/extra/module/demo），与插件 wnd_module_api + '/' + module 同形。
// signal 可选：外壳切模块时传入上一轮之外的新取消信号，被 abort 的请求会抛错、由本函数按失败收尾。
// wkr_request_api 已是 throw 模型：失败抛错、成功直接返回信封里的 data（即 {type,structure,...}）。
// 失败时本函数只清空容器并记录原因（wkr_embed_last_error），不再往容器写错误框——错误呈现统一交给
// 外壳的错误区，避免公共层与外壳各画一份重复错误。按 type 分发 html / form（对齐插件 wnd_ajax_embed）；
// 若要加 filter 等其它分支，按插件同位置扩展即可。
async function wkr_ajax_embed( container, modulePath, params = {}, signal = null ) {
	const el    = typeof container === 'object' ? container : document.querySelector( container );
	const query = Object.assign( {}, params );
	const url   = wkr_resource_url( wkr_module_api, 'module', modulePath );

	if ( ! el ) {
		return false;
	}

	// 请求前锁定当前高度：旧内容保持原位（遮罩只覆盖、不撑落），替换后再向新高度平滑过渡。
	wkr_transition_height( el );

	let payload;

	try {
		payload = await wkr_request_api( url, query, 'GET', {}, { signal: signal } );
	} catch ( error ) {
		// 清空容器去掉旧模块内容，错误文案交外壳展示；这里不再重复渲染错误框。
		wkr_inner_html( el, '' );
		wkr_transition_height( el, wkr_transition_time );
		wkr_embed_last_error = ( error && error.message ) || 'Module load failed';
		return false;
	}

	payload = payload || {};

	if ( payload.type === 'html' ) {
		wkr_inner_html( el, payload.structure || '' );
		wkr_transition_height( el, wkr_transition_time );
		wkr_embed_last_error = '';
		return true;
	}

	if ( payload.type === 'form' ) {
		try {
			await wkr_render_form( el, payload.structure || {} );
			wkr_embed_last_error = '';
			return true;
		} catch ( error ) {
			wkr_inner_html( el, '' );
			wkr_transition_height( el, wkr_transition_time );
			wkr_embed_last_error = ( error && error.message ) || 'Form render failed';
			return false;
		}
	}

	wkr_inner_html( el, '' );
	wkr_transition_height( el, wkr_transition_time );
	wkr_embed_last_error = 'Unsupported module type: ' + String( payload.type );
	return false;
}

// 读 hash 单个参数；模块侧按需用（对齐插件 wnd_get_hash_param）。
function wkr_get_hash_param( key ) {
	const hash = window.location.hash.slice( 1 );
	return new URLSearchParams( hash ).get( key );
}

// 读当前 hash 的全部参数为普通对象；外壳 parseHash 用它，对齐插件 load_module_from_hash。
function wkr_get_hash_params() {
	const hash = window.location.hash.slice( 1 );
	const out  = {};
	new URLSearchParams( hash ).forEach( function ( value, key ) {
		out[ key ] = value;
	} );
	return out;
}

// 写回 hash：先删 ignore 键、再合并 obj（null/undefined 视为删除），最后写回 location.hash。
// 与插件 wnd_update_url_hash 同形——这是模块侧「改筛选→同步 URL」的既定写入口，非冗余。
function wkr_update_url_hash( obj = {}, ignore = [] ) {
	const current = new URLSearchParams( location.hash.slice( 1 ) );

	if ( Array.isArray( ignore ) && ignore.length ) {
		ignore.forEach( function ( key ) {
			current.delete( key );
		} );
	}

	for ( const key in obj ) {
		if ( ignore.includes( key ) ) {
			continue;
		}
		const value = obj[ key ];
		if ( value === null || value === undefined ) {
			current.delete( key );
		} else {
			current.set( key, value );
		}
	}

	const next = current.toString();
	window.location.hash = next ? decodeURIComponent( next ) : '';
}

// 面板登录入口：走动作封装，端点固定 action/auth/logout。
async function wkr_logout() {
	return wkr_action( 'auth/logout' );
}

function wkr_escape_html( value ) {
	return String( value ).replace( /[&<>"']/g, function ( c ) {
		return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
	} );
}

// 与插件 wnd_reset_modal 对齐：确保 #modal 存在并复位到关闭态。
// 容器按需 append 到 body（而非写死在面板外壳），使任意页面都能弹窗复用同一份模块。
function wkr_reset_modal() {
	let modal = document.querySelector( '#modal' );

	if ( ! modal ) {
		modal = document.createElement( 'div' );
		modal.id        = 'modal';
		modal.className = 'modal';
		modal.innerHTML = '<div class="modal-background"></div>' +
			'<div class="modal-content"><div class="modal-entry content"></div></div>' +
			'<button class="modal-close is-large" aria-label="close"></button>';
		document.body.appendChild( modal );
	}

	const modalEntry = modal.querySelector( '.modal-entry' );

	modalEntry.innerHTML = '';
	modal.classList.remove( 'is-active' );
	modalEntry.classList.remove( 'box' );
	modalEntry.style.height = '0';
}

// 与插件 wnd_alert_modal 对齐：把内容塞进弹窗并打开；box=false 用于纯消息、不带白底边框。
function wkr_alert_modal( content, box = true ) {
	wkr_reset_modal();

	const modal      = document.querySelector( '#modal' );
	const modalEntry = modal.querySelector( '.modal-entry' );

	modal.classList.add( 'is-active' );
	if ( box ) {
		modalEntry.classList.add( 'box' );
	}

	wkr_inner_html( modalEntry, content );
	wkr_transition_height( modalEntry, wkr_transition_time );
}

// 与插件 wnd_ajax_modal 对齐：请求模块并把结构以弹窗呈现，本质是 wkr_ajax_embed 到 '#modal .modal-entry'。
// 加载期间先显示 loading；失败时 wkr_ajax_embed 已清空容器，这里把原因显示在弹窗内，保持打开供用户知晓。
// callback 在模块落地后调用，形状与插件一致（函数或全局函数名）。
async function wkr_ajax_modal( modulePath, params = {}, callback = '' ) {
	wkr_alert_modal( '<div class="has-text-centered"><span class="icon"><i class="fa-solid fa-circle-notch fa-spin"></i></span> Loading…</div>', true );

	const ok = await wkr_ajax_embed( '#modal .modal-entry', modulePath, params );

	if ( ! ok ) {
		const message = wkr_escape_html( wkr_embed_last_error || 'Module load failed' );
		wkr_alert_modal( '<div class="notification is-danger is-light">' + message + '</div>', false );
		return false;
	}

	if ( callback ) {
		if ( typeof callback === 'function' ) {
			callback();
		} else if ( typeof window[callback] === 'function' ) {
			window[callback]();
		}
	}

	return true;
}

// 与插件 main.js 的全局 click 对齐：点关闭按钮或遮罩关闭弹窗。
document.addEventListener( 'click', function ( event ) {
	const target = event.target;
	if ( ! target || ! target.classList ) {
		return;
	}

	if ( target.classList.contains( 'modal-close' ) || target.classList.contains( 'modal-background' ) ) {
		wkr_reset_modal();
	}
} );
