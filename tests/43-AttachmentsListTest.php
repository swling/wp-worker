<?php
declare( strict_types=1 );

use App\Api\Module\Admin\AdminAttachments;
use App\Api\Module\Attachments;
use App\Auth\Auth;
use App\DB\Database;
use App\Frontend\DashboardMenu;
use App\Http\Request;
use App\Router;
use App\Service\OssService;

/**
 * 附件列表：用户端只看自己、管理端看全部，照搬插件 Wnd_Attachments 的 module_data / tabs / i18n。
 */

/**
 * 建附件表并播种两个普通用户与一个管理员；返回连接与是否摘掉 OSS URL 回调。
 *
 * @param array<int, array<int, string>> $rolesByUser 用户 ID 到角色
 * @return array{0: Database, 1: bool}
 */
function attachmentListFixture( array $rolesByUser = array( 7 => array( 'author' ), 8 => array( 'author' ), 9 => array( 'administrator' ) ) ): array {
	$database = postActionFixture( $rolesByUser );
	$database->connection()->exec( 'CREATE TABLE wp_wnd_attachments ( ID INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER, file_path TEXT, attachment_id INTEGER, mime_type TEXT, meta_key TEXT, created_at INTEGER, status INTEGER )' );

	// 前序 OSS 用例注册的 URL 回调依赖 options 表，本夹具不建该表；临时摘掉，用完还原。
	$removed = remove_filter( 'wkr_attachment_url', array( OssService::class, 'rewriteUrl' ) );

	return array( $database, $removed );
}

/**
 * @param bool $removed 是否曾摘掉 OSS URL 回调
 * @return void 无返回值
 */
function restoreAttachmentUrlHook( bool $removed ): void {
	if ( $removed ) {
		add_filter( 'wkr_attachment_url', array( OssService::class, 'rewriteUrl' ), 10, 2 );
	}
}

/**
 * 播种四条附件：两个用户各两条，覆盖图片/视频/文档与状态 0。
 *
 * @param Database $database 测试连接
 * @return void 无返回值
 */
function seedAttachmentRows( Database $database ): void {
	$medoo = $database->connection();
	$rows  = array(
		array( 'ID' => 1, 'user_id' => 7, 'file_path' => '2026/01/a.png', 'mime_type' => 'image/png', 'meta_key' => '', 'created_at' => 1767225600, 'status' => 1 ),
		array( 'ID' => 2, 'user_id' => 7, 'file_path' => '2026/01/b.mp4', 'mime_type' => 'video/mp4', 'meta_key' => '', 'created_at' => 1767225601, 'status' => 1 ),
		array( 'ID' => 3, 'user_id' => 8, 'file_path' => '2026/01/c.jpg', 'mime_type' => 'image/jpeg', 'meta_key' => '', 'created_at' => 1767225602, 'status' => 1 ),
		array( 'ID' => 4, 'user_id' => 8, 'file_path' => '2026/01/d.pdf', 'mime_type' => 'application/pdf', 'meta_key' => 'file', 'created_at' => 1767225603, 'status' => 0 ),
	);

	foreach ( $rows as $row ) {
		$medoo->insert( 'wnd_attachments', $row );
	}
}

/**
 * 以指定角色 dispatch 模块，返回响应 body。
 *
 * @param array<int, string> $roles 当前用户角色
 * @param string             $path  模块路径
 * @param bool               $loggedIn 是否解析登录身份
 * @return string 响应 body
 */
function attachmentModuleDispatch( array $roles, string $path, bool $loggedIn = true ): string {
	$fixture = permissionFunctionFixture( $roles );
	if ( $loggedIn ) {
		resolvePermissionIdentity( $fixture[1] );
	} else {
		Auth::clearCurrentUser();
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

test( 'Attachments 是 Vue 模块：module_data + attachments.vue + wkr_query/wkr_action 接线', function (): void {
	$body = attachmentModuleDispatch( array( 'author' ), '/api/module/attachments' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '"request_url":"/api/module/attachments"' ) );
	assertTrue( str_contains( $body, 'var module_data = ' ) );
	assertTrue( str_contains( $body, 'vue-attachments-app' ) );
	assertTrue( str_contains( $body, 'class App_Filter extends Filter' ) );
	assertTrue( str_contains( $body, "wkr_query('attachments'" ) );
	assertTrue( str_contains( $body, "wkr_action('attachment/delete'" ) );
	assertTrue( str_contains( $body, 'wkr_mount_vue' ) );
	// 分页与 posts 共用同一组件：模板里只有一行标签，不再各写一份导航 HTML。
	// attachments 接口仍返回 number，posts 接口已收敛到 items，number 由 items.length 现算。
	$template = file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/attachments.vue' );
	$postsTemplate = file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/posts.vue' );
	assertNotSame( false, $template );
	assertNotSame( false, $postsTemplate );
	$attachmentTag = '<wkr-pagination :paged="param.paged" :number="data.number" :per-page="param.number" @turn="update_filter(\'paged\', $event)"></wkr-pagination>';
	$postsTag      = '<wkr-pagination :paged="param.paged" :number="data.items.length" :per-page="param.number" @turn="update_filter(\'paged\', $event)"></wkr-pagination>';
	assertTrue( str_contains( $template, $attachmentTag ) );
	assertTrue( str_contains( $postsTemplate, $postsTag ) );
	assertTrue( ! str_contains( $template, 'class="pagination-previous"' ) );
	assertTrue( ! str_contains( $postsTemplate, 'class="pagination-previous"' ) );
} );

test( '匿名访问 attachments 模块返回 401', function (): void {
	$body = attachmentModuleDispatch( array( 'author' ), '/api/module/attachments', false );

	assertTrue( str_contains( $body, '"status":401' ) );
	assertTrue( str_contains( $body, 'unauthorized' ) );
} );

test( 'Attachments 下发类型 tabs/i18n，user_id 固定当前用户且不受 hash 影响', function (): void {
	$fixture = permissionFunctionFixture( array( 'author' ) );
	resolvePermissionIdentity( $fixture[1] );

	$module = new Attachments( $fixture[1] );
	$method = new ReflectionMethod( $module, 'buildModuleData' );
	$data   = $method->invoke( $module );

	assertSame( '7', $data['param']['user_id'] );
	assertSame( 'any', $data['param']['type'] );
	assertSame( \App\Schema\ContentSchema::getArchivePerPage(), $data['param']['number'] );
	assertSame( array( 'type' ), array_column( $data['tabs'], 'key' ) );
	assertContains( 'image', $data['tabs'][0]['options'] );
	assertContains( 'file', $data['tabs'][0]['options'] );
	assertSame( 0, $data['is_manager'] );
	assertTrue( isset( $data['i18n']['confirm_delete'] ) );

	$html = $module->render( array(), array( 'user_id' => '999', 'type' => 'image' ) );
	assertSame( 1, preg_match( '/var module_data = (\{.*?\});/s', $html, $match ) );
	$embedded = json_decode( $match[1], true );
	assertSame( '7', $embedded['param']['user_id'], 'hash 里的 user_id 不能放大范围' );
	assertSame( 'image', $embedded['param']['type'] );
} );

test( 'AdminAttachments 按 admin 角色隔离，复用同一份模板并放开全部用户', function (): void {
	$body = attachmentModuleDispatch( array( 'administrator' ), '/api/module/admin/admin-attachments' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '"request_url":"/api/module/admin/admin-attachments"' ) );
	assertTrue( str_contains( $body, 'vue-attachments-app' ) );
	assertTrue( str_contains( $body, '\"user_id\":\"any\"' ) );
	assertTrue( str_contains( $body, '\"is_manager\":1' ) );

	$editor = attachmentModuleDispatch( array( 'editor' ), '/api/module/admin/admin-attachments' );
	assertTrue( str_contains( $editor, '"status":403' ) );

	assertSame( Attachments::class, get_parent_class( AdminAttachments::class ) );
	assertSame( 'attachments.vue', ( new ReflectionMethod( AdminAttachments::class, 'getTemplateRelPath' ) )->invoke( new AdminAttachments( permissionFunctionFixture( array( 'administrator' ) )[1] ) ) );
} );

test( '两个附件模块都进入菜单，管理员项带 admin 门槛', function (): void {
	$classes = DashboardMenu::coreClasses();
	assertTrue( in_array( Attachments::class, $classes, true ) );
	assertTrue( in_array( AdminAttachments::class, $classes, true ) );

	assertSame( 'attachments', Attachments::getModulePath() );
	assertSame( 'admin/admin-attachments', AdminAttachments::getModulePath() );
	assertSame( 'user', Attachments::getMenuItem()['role'] );
	assertSame( 'admin', AdminAttachments::getMenuItem()['role'] );
} );

test( 'query/attachments 普通用户恒查自己的附件，user_id 参数不能越权', function (): void {
	[ $database, $removed ] = attachmentListFixture();

	try {
		seedAttachmentRows( $database );

		$body = queryAction( $database, '/api/query/attachments', 7, array( 'user_id' => '8' ) );

		assertSame( 200, $body['status'] );
		assertSame( 2, $body['data']['number'] );
		assertSame( array( 2, 1 ), array_map( static fn ( array $row ): int => (int) $row['ID'], $body['data']['results'] ) );
		assertTrue( str_contains( $body['data']['results'][0]['url'], '2026/01/b.mp4' ) );
	} finally {
		restoreAttachmentUrlHook( $removed );
	}
} );

test( 'query/attachments 管理员可查全部或按 user_id 筛选，并按 MIME 前缀与状态过滤', function (): void {
	[ $database, $removed ] = attachmentListFixture();

	try {
		seedAttachmentRows( $database );

		$all = queryAction( $database, '/api/query/attachments', 9 );
		assertSame( 200, $all['status'] );
		assertSame( 4, $all['data']['number'] );

		$byUser = queryAction( $database, '/api/query/attachments', 9, array( 'user_id' => '8' ) );
		assertSame( 2, $byUser['data']['number'] );
		assertSame( array( 4, 3 ), array_map( static fn ( array $row ): int => (int) $row['ID'], $byUser['data']['results'] ) );

		$images = queryAction( $database, '/api/query/attachments', 9, array( 'type' => 'image' ) );
		assertSame( array( 3, 1 ), array_map( static fn ( array $row ): int => (int) $row['ID'], $images['data']['results'] ) );

		$inactiveFiles = queryAction( $database, '/api/query/attachments', 9, array( 'type' => 'file', 'status' => '0' ) );
		assertSame( 4, (int) $inactiveFiles['data']['results'][0]['ID'] );

		$paged = queryAction( $database, '/api/query/attachments', 7, array( 'number' => '1', 'paged' => '2' ) );
		assertSame( 1, $paged['data']['number'] );
		assertSame( 1, (int) $paged['data']['results'][0]['ID'] );

		$tooMany = queryAction( $database, '/api/query/attachments', 9, array( 'number' => '101' ) );
		assertSame( 400, $tooMany['status'] );

		$anonymous = queryAction( $database, '/api/query/attachments', null );
		assertSame( 401, $anonymous['status'] );
	} finally {
		restoreAttachmentUrlHook( $removed );
	}
} );

/**
 * 读取方法源码，用于断言职责是否落在正确的方法上。
 *
 * @param class-string $class  类名
 * @param string       $method 方法名
 * @return string 方法源码；读不到返回空串
 */
function attachmentMethodSource( string $class, string $method ): string {
	$reflection = new ReflectionMethod( $class, $method );
	$lines      = file( $reflection->getFileName() );

	if ( $lines === false ) {
		return '';
	}

	return implode( '', array_slice( $lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1 ) );
}

test( '附件列表图标名有效，权限判定与数据库查询各归其位', function (): void {
	// 前端按 'fa-' + icon 拼类名，FA6 中回形针是 paperclip，paper-clip 不存在。
	assertSame( 'paperclip', Attachments::getMenuItem()['icon'] );
	assertSame( 'paperclip', AdminAttachments::getMenuItem()['icon'] );

	// 模块与查询接口统一用 is_manager() 判身份，不再有 current_user_can /
	// has_role_or_higher / attachmentOwner()==='any' 这些分散判断；
	// 查询接口在 checkAccess 判定一次存属性（parseData 读两处），模块只在 buildModuleData 下发时用一次，
	// 用一次故不提升为属性。
	$moduleAccess = attachmentMethodSource( Attachments::class, 'checkAccess' );
	$moduleParse  = attachmentMethodSource( Attachments::class, 'buildModuleData' );
	$queryAccess  = attachmentMethodSource( \App\Api\Query\Attachments::class, 'checkAccess' );
	$queryParse   = attachmentMethodSource( \App\Api\Query\Attachments::class, 'parseData' );
	assertTrue( str_contains( $moduleParse, 'is_manager()' ) );
	assertTrue( ! str_contains( $moduleAccess, 'is_manager()' ) );
	assertTrue( str_contains( $queryAccess, 'is_manager()' ) );
	foreach ( array( $moduleAccess, $moduleParse, $queryAccess, $queryParse ) as $source ) {
		assertTrue( ! str_contains( $source, 'current_user_can' ) );
		assertTrue( ! str_contains( $source, 'has_role_or_higher' ) );
		assertTrue( ! str_contains( $source, "attachmentOwner() === 'any'" ) );
	}

	// 模块无 isManager 属性中转：直调 buildModuleData 直接读当前身份，未登录时不下发管理标记。
	$fixture = permissionFunctionFixture( array( 'administrator' ) );
	$user    = new Attachments( $fixture[1] );
	assertTrue( ! property_exists( $user, 'isManager' ) );
	Auth::clearCurrentUser();
	$userData = ( new ReflectionMethod( $user, 'buildModuleData' ) )->invoke( $user );
	assertSame( 0, $userData['is_manager'] );

	// 查询层收口：MIME 映射归查询类，API 只调查询类、不直接操作表。
	$queryClass  = \App\DB\Query\AttachmentsQuery::class;
	$querySource = attachmentMethodSource( \App\Api\Query\Attachments::class, 'query' );
	assertSame( 'image/', $queryClass::MIME_PREFIXES['image'] );
	assertTrue( str_contains( $querySource, 'new AttachmentsQuery()' ) );
	assertTrue( ! str_contains( $querySource, 'new WndAttachments()' ) );
} );
