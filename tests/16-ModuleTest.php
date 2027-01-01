<?php
declare( strict_types=1 );

use App\Http\Request;
use App\Router;

/**
 * 模块系统：类即接口，Router 按路径命中，后端返插件同形 {type,structure,request_url} 三元组。
 *
 * structure 是一段带内联 <script>var module_data=...</script> 的 HTML 字符串，
 * 前端 wkr.js 用 wkr_inner_html 塞进容器并重执行内联 <script> 建 Vue 实例——
 * 与插件 Wnd_Module / wnd_ajax_embed / wnd_inner_html 的机制一致。
 */

function moduleDispatch( string $path, bool $loggedIn = true, string $role = 'author' ): string {
	$fixture = permissionFunctionFixture( array( $role ) );
	if ( $loggedIn ) {
		resolvePermissionIdentity( $fixture[1] );
	}

	$_SERVER['REQUEST_URI']    = $path;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array();

	$request  = Request::fromGlobals();
	$response = ( new Router( $fixture[1] ) )->dispatch( $request );

	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = (string) ob_get_clean();
	error_reporting( $level );

	return $body;
}

test( '模块类由 Router 按路径命中，返回 {type,structure,request_url} 三元组（插件同形）', function (): void {
	$body = moduleDispatch( '/api/module/overview' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '"type":"html"' ) );
	assertTrue( str_contains( $body, '"structure":"<' ) );
	assertTrue( str_contains( $body, '"request_url":"/api/module/overview"' ) );
	// Vue 模块：build 前置 module_data 内联脚本，再拼平行目录里的 overview.vue（自挂载）。
	assertTrue( str_contains( $body, 'var module_data = ' ) );
	assertTrue( str_contains( $body, 'overview-app' ) );
	// 模块收尾走 wkr_mount_vue（自动卸载防泄漏），而非裸 Vue.createApp().mount()。
	assertTrue( str_contains( $body, 'wkr_mount_vue' ) );
} );

test( '匿名访问面板模块返回 401（Overview::checkAccess 抛 unauthorized）', function (): void {
	$body = moduleDispatch( '/api/module/overview', false );

	assertTrue( str_contains( $body, '"status":401' ) );
	assertTrue( str_contains( $body, 'unauthorized' ) );
} );

test( '普通用户概览只读站点与健康，不请求 users 列表', function (): void {
	$body = moduleDispatch( '/api/module/overview' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, 'overview-app' ) );
	assertTrue( str_contains( $body, 'wkr_query' ) );
	assertTrue( str_contains( $body, 'health' ) );
	assertFalse( str_contains( $body, 'recentUsers' ) );
	assertFalse( str_contains( $body, 'wkr_query( \'users\'' ) );
} );

test( '管理员概览含最近用户，且仅管理员可访问', function (): void {
	$admin = moduleDispatch( '/api/module/admin/overview', true, 'administrator' );

	assertTrue( str_contains( $admin, '"status":200' ) );
	assertTrue( str_contains( $admin, '"request_url":"/api/module/admin/overview"' ) );
	assertTrue( str_contains( $admin, 'admin-overview-app' ) );
	assertTrue( str_contains( $admin, 'recentUsers' ) );
	assertTrue( str_contains( $admin, 'wkr_query( \'users\'' ) );

	$author = moduleDispatch( '/api/module/admin/overview' );
	assertTrue( str_contains( $author, '"status":403' ) );
	assertTrue( str_contains( $author, 'Administrator required' ) );

	$anonymous = moduleDispatch( '/api/module/admin/overview', false );
	assertTrue( str_contains( $anonymous, '"status":401' ) );
} );

test( 'Permissions 也是 Vue 模块：命中路径后返回自挂载模板（读 session 接口）', function (): void {
	$body = moduleDispatch( '/api/module/permissions' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '"type":"html"' ) );
	// 同 overview 机制：module_data 内联脚本 + 平行目录 permissions.vue + wkr_mount_vue 收尾。
	assertTrue( str_contains( $body, 'var module_data = ' ) );
	assertTrue( str_contains( $body, 'permissions-app' ) );
	assertTrue( str_contains( $body, 'wkr_mount_vue' ) );
	// 业务数据不在后端塞，模板经封装函数 wkr_query 调 auth/session（基址在公共层拼）。
	assertTrue( str_contains( $body, 'wkr_query' ) );
	assertTrue( str_contains( $body, 'auth/session' ) );
} );

test( '匿名访问 Permissions 同样返回 401', function (): void {
	$body = moduleDispatch( '/api/module/permissions', false );

	assertTrue( str_contains( $body, '"status":401' ) );
	assertTrue( str_contains( $body, 'unauthorized' ) );
} );

test( '未定义的模块类返回 404，非法类名返回 404', function (): void {
	$missing = moduleDispatch( '/api/module/missing' );

	assertTrue( str_contains( $missing, '"status":404' ) );
	assertTrue( str_contains( $missing, 'endpoint_not_found' ) );

	$invalid = moduleDispatch( '/api/module/bad.name' );

	assertTrue( str_contains( $invalid, '"status":404' ) );
} );

test( 'Login 是游客可访问的独立模块：/api/module/login 返回自挂载登录框（不进菜单）', function (): void {
	// 以游客身份访问，验证登录模块不需要鉴权即可取到——它是登录入口的必要例外。
	$body = moduleDispatch( '/api/module/login', false );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '"type":"html"' ) );
	// 与其他 Vue 模块同机制：module_data 内联脚本 + 平行目录 login.vue + wkr_mount_vue 收尾。
	assertTrue( str_contains( $body, 'var module_data = ' ) );
	assertTrue( str_contains( $body, 'login-app' ) );
	assertTrue( str_contains( $body, 'wkr_mount_vue' ) );
	// 提交走动作封装 auth/login，模块自足，弹窗内同样能独立提交，不依赖外壳的 submitLogin。
	assertTrue( str_contains( $body, 'wkr_action' ) );
	assertTrue( str_contains( $body, 'auth/login' ) );
} );

test( 'WKR_ROOT 常量指向项目根，模板定位据此展开', function (): void {
	$root = dirname( __DIR__ );

	assertTrue( defined( 'WKR_ROOT' ) );
	assertSame( $root, WKR_ROOT );
	assertTrue( is_file( WKR_ROOT . '/bootstrap.php' ) );
	assertTrue( is_file( WKR_ROOT . '/src/Api/ModuleVue/overview.vue' ) );

	// Overview 的 .vue 能被定位并读取，说明 ModuleApiVue 用的正是这个根。
	$body = moduleDispatch( '/api/module/overview' );
	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, 'overview-app' ) );
} );

/**
 * Vue 模块模板缺失分支：覆盖 HttpException::internal。
 * 动态造一个「有模块类、无对应 .vue 模板」的临时主题模块，走 Router 拿结构化 500。
 * 守护点：若哪天把 internal() 工厂删了，getTemplateFile() 会抛 Call to undefined method 的 \Error
 * （非 HttpException，Router 不接），本用例即 FAIL——正是这条潜伏分支不该裸奔的理由。
 */
test( 'Vue 模块模板缺失：Router 返回结构化 500（覆盖 HttpException::internal）', function (): void {
	$theme    = wkrTestThemeName( 'module-missing-tpl-test' );
	$root     = wkrTestThemeRoot( 'module-missing-tpl-test' );
	$classDir = $root . '/Api/Module';

	mkdir( $classDir, 0777, true );
	file_put_contents(
		$classDir . '/NoTpl.php',
		"<?php\nnamespace App\\Theme\\Api\\Module;\n\nuse App\\Api\\ModuleApiVue;\n\nfinal class NoTpl extends ModuleApiVue {}\n"
	);

	$previous             = $_SERVER['WKR_THEME'] ?? null;
	$_SERVER['WKR_THEME'] = $theme;

	try {
		$body = moduleDispatch( '/api/extra/module/no-tpl' );

		assertTrue( str_contains( $body, '"status":500' ) );
		assertTrue( str_contains( $body, 'module_template_missing' ) );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}

		unlink( $classDir . '/NoTpl.php' );
		rmdir( $classDir );
		rmdir( $root . '/Api' );
		rmdir( $root );
	}
} );
