<?php
declare( strict_types=1 );

use App\Api\Module\Admin\AdminPosts;
use App\Frontend\DashboardMenu;
use App\Http\Request;
use App\Router;

/**
 * 管理员文章列表模块：按 admin 角色门槛隔离，可查看全部作者的文章。
 * 与 tests/39 的「我的文章」对照：本模块不固定 author，editor 也进不来。
 */

/**
 * 以指定角色 dispatch 模块，返回响应信封 body。
 *
 * @param array<int, string> $roles 当前用户角色
 * @param string             $path  模块路径
 * @param bool               $loggedIn 是否解析登录身份
 * @return string 响应 body
 */
function adminPostsDispatch( array $roles, string $path, bool $loggedIn = true ): string {
	$fixture = permissionFunctionFixture( $roles );
	if ( $loggedIn ) {
		resolvePermissionIdentity( $fixture[1] );
	} else {
		\App\Auth\Auth::clearCurrentUser();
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

test( 'AdminPosts 继承 Posts，只覆盖菜单/鉴权/模板路径/作者范围四个差异点', function (): void {
	$parent = get_parent_class( AdminPosts::class );
	assertSame( \App\Api\Module\Posts::class, $parent );

	// 差异点均在本类声明；buildModuleData 与三组 tabs 不重复实现，直接继承。
	$own = array_map(
		static fn ( ReflectionMethod $m ): string => $m->getName(),
		(new ReflectionClass( AdminPosts::class ))->getMethods( ReflectionMethod::IS_PROTECTED | ReflectionMethod::IS_PUBLIC )
	);
	$own = array_values( array_filter( $own, static fn ( string $name ): bool => ( new ReflectionMethod( AdminPosts::class, $name ) )->getDeclaringClass()->getName() === AdminPosts::class ) );

	assertContains( 'checkAccess', $own );
	assertContains( 'getTemplateRelPath', $own );
	assertContains( 'authorScope', $own );
	assertFalse( in_array( 'buildModuleData', $own, true ), 'buildModuleData 应继承 Posts，不复制' );
} );

test( 'AdminPosts 命中多级路径后复用 posts.vue：module_data + 同一挂载点 + wkr_mount_vue', function (): void {
	$body = adminPostsDispatch( array( 'administrator' ), '/api/module/admin/admin-posts' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '"type":"html"' ) );
	assertTrue( str_contains( $body, '"request_url":"/api/module/admin/admin-posts"' ) );
	assertTrue( str_contains( $body, 'var module_data = ' ) );
	// 模板复用 Posts 的 posts.vue：挂载点与 Filter 类名都是 posts.vue 原样，不另存副本。
	assertTrue( str_contains( $body, 'vue-posts-app' ) );
	assertTrue( str_contains( $body, 'class App_Filter extends Filter' ) );
	assertTrue( str_contains( $body, 'wkr_mount_vue' ) );
	assertTrue( str_contains( $body, "wkr_query('posts'" ) );
	assertFalse( is_file( dirname( __DIR__ ) . '/src/Api/ModuleVue/admin/admin-posts.vue' ), '不应存在模板副本' );
} );

test( '匿名访问 AdminPosts 返回 401', function (): void {
	$body = adminPostsDispatch( array( 'administrator' ), '/api/module/admin/admin-posts', false );

	assertTrue( str_contains( $body, '"status":401' ) );
	assertTrue( str_contains( $body, 'unauthorized' ) );
} );

test( 'author 与 editor 访问 AdminPosts 返回 403：editor 虽有 manage_others 仍按角色门槛挡住', function (): void {
	$authorBody = adminPostsDispatch( array( 'author' ), '/api/module/admin/admin-posts' );
	assertTrue( str_contains( $authorBody, '"status":403' ) );
	assertTrue( str_contains( $authorBody, 'forbidden' ) );

	$editorBody = adminPostsDispatch( array( 'editor' ), '/api/module/admin/admin-posts' );
	assertTrue( str_contains( $editorBody, '"status":403' ) );
	assertTrue( str_contains( $editorBody, 'forbidden' ) );
} );

test( 'AdminPosts 的 module_data 不固定 author，固定 admin 上下文与缺省排序', function (): void {
	$fixture = permissionFunctionFixture( array( 'administrator' ) );
	resolvePermissionIdentity( $fixture[1] );

	$module = new AdminPosts( $fixture[1] );
	$method = new ReflectionMethod( $module, 'buildModuleData' );
	$data   = $method->invoke( $module );

	assertFalse( array_key_exists( 'author', $data['param'] ), '管理员列表不固定作者，可见全部文章' );
	assertSame( 'admin', $data['param']['context'] );
	assertSame( 'any', $data['param']['status'] );
	assertSame( 'post_date', $data['param']['orderby'] );
	assertSame( \App\Schema\ContentSchema::getArchivePerPage(), $data['param']['number'] );
	assertSame( array( 'orderby', 'status', 'post_type' ), array_column( $data['tabs'], 'key' ) );
} );

test( 'AdminPosts 透传 hash 筛选参数，覆盖缺省排序', function (): void {
	$fixture = permissionFunctionFixture( array( 'administrator' ) );
	$module  = new AdminPosts( $fixture[1] );

	$html = $module->render(
		array(),
		array( 'status' => 'draft', 'paged' => '2', 'orderby' => 'total_views' )
	);

	assertSame( 1, preg_match( '/var module_data = (\{.*?\});/s', $html, $match ) );
	$data = json_decode( $match[1], true );

	assertSame( 'draft', $data['param']['status'] );
	assertSame( '2', $data['param']['paged'] );
	assertSame( 'total_views', $data['param']['orderby'] );
	assertSame( 'admin', $data['param']['context'] );
	assertFalse( array_key_exists( 'author', $data['param'] ) );
} );

test( 'AdminPosts 已进入菜单且 role=admin，仅管理员可见', function (): void {
	assertSame( 'admin/admin-posts', AdminPosts::getModulePath() );

	$classes = DashboardMenu::coreClasses();
	assertTrue( in_array( AdminPosts::class, $classes, true ) );

	$item = AdminPosts::getMenuItem();
	assertSame( 'admin/admin-posts', $item['id'] );
	assertSame( 'admin', $item['role'] );

	// author 登录后菜单不含 admin 项；administrator 登录后包含。
	$authorFixture = permissionFunctionFixture( array( 'author' ) );
	resolvePermissionIdentity( $authorFixture[1] );
	$authorIds = array_column( DashboardMenu::menu(), 'id' );
	assertFalse( in_array( 'admin/admin-posts', $authorIds, true ) );

	$adminFixture = permissionFunctionFixture( array( 'administrator' ) );
	resolvePermissionIdentity( $adminFixture[1] );
	$adminIds = array_column( DashboardMenu::menu(), 'id' );
	assertTrue( in_array( 'admin/admin-posts', $adminIds, true ) );
} );

test( '管理员可查到全部作者的文章：query 层对 manage_others 放开作者范围', function (): void {
	// 文章分属作者 7、8；查询者 9 是管理员，持有 manage_others 可看全部作者。
	$database = postActionFixture(
		array(
			7 => array( 'author' ),
			8 => array( 'author' ),
			9 => array( 'administrator' ),
		)
	);
	$wpdb     = postsQueryFixture();
	$medoo    = $wpdb->medoo();

	// 两篇文章分属不同作者，管理员查询应全部可见。
	foreach ( array( 401 => 7, 402 => 8 ) as $id => $author ) {
		$medoo->insert(
			'posts',
			array( 'ID' => $id, 'post_author' => $author, 'post_status' => 'publish', 'post_title' => 'Admin row ' . $id, 'post_date' => '2026-01-01 00:00:00' )
		);
	}

	$body = queryAction(
		$database,
		'/api/query/posts',
		9,
		array( 'context' => 'admin', 'status' => 'any' )
	);

	assertSame( 200, $body['status'] );
	$ids = array_column( $body['data']['results'], 'ID' );
	assertContains( 401, array_map( 'intval', $ids ), '管理员应看到其他作者的文章' );
	assertContains( 402, array_map( 'intval', $ids ) );
} );
