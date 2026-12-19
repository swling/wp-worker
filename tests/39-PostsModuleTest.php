<?php
declare( strict_types=1 );

use App\Api\Module\Posts;
use App\Frontend\DashboardMenu;

/**
 * 插件 posts 列表移植：模块照搬插件的结构（module_data + 自挂载模板 + Filter 基类），
 * query 输出补插件同形字段；缩略图等未补齐能力按约定占位并标 TODO。
 */

test( 'Posts 是 Vue 模块：Router 命中后返回 module_data + posts.vue + wkr_mount_vue', function (): void {
	$body = moduleDispatch( '/api/module/posts' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '"type":"html"' ) );
	assertTrue( str_contains( $body, '"request_url":"/api/module/posts"' ) );
	assertTrue( str_contains( $body, 'var module_data = ' ) );
	assertTrue( str_contains( $body, 'vue-posts-app' ) );
	assertTrue( str_contains( $body, 'wkr_mount_vue' ) );
	// 照搬插件的 Filter 继承链与查询入口，只换 wkr_ 前缀。
	assertTrue( str_contains( $body, 'class App_Filter extends Filter' ) );
	assertTrue( str_contains( $body, "wkr_query('posts'" ) );
	assertTrue( str_contains( $body, 'wkr_ajax_modal' ) );
} );

test( '匿名访问 posts 模块返回 401（与插件 Wnd_User_Posts::check 同口径）', function (): void {
	$body = moduleDispatch( '/api/module/posts', false );

	assertTrue( str_contains( $body, '"status":401' ) );
	assertTrue( str_contains( $body, 'unauthorized' ) );
} );

test( 'Posts 的 module_data 带筛选初值与三组 tabs（状态、类型按项目声明生成）', function (): void {
	$fixture = permissionFunctionFixture( array( 'author' ) );
	resolvePermissionIdentity( $fixture[1] );

	$module = new Posts( $fixture[1] );
	$method = new ReflectionMethod( $module, 'buildModuleData' );
	$data   = $method->invoke( $module );

	assertSame( 'any', $data['param']['status'] );
	// 面板查询必须带 admin 上下文，否则状态筛选（draft/pending 等）被公开白名单拒绝返回 400。
	assertSame( 'admin', $data['param']['context'] );
	// 面板 posts 是「我的文章」：author 固定当前用户，editor/admin 也只看自己。
	assertSame( 7, $data['param']['author'] );
	// 每页条数作为初始参数下发，Filter 初值直接带 number，前端无需单独读取。
	assertSame( \App\Schema\ContentSchema::getArchivePerPage(), $data['param']['number'] );
	assertSame( array( 'orderby', 'status', 'post_type' ), array_column( $data['tabs'], 'key' ) );
	// 状态与类型的「全部」都为 any，分别由权限层与查询层展开；浏览排序为语义值。
	assertContains( 'any', $data['tabs'][1]['options'] );
	assertContains( 'any', $data['tabs'][2]['options'] );
	assertContains( 'total_views', $data['tabs'][0]['options'] );
	assertContains( 'revision', $data['tabs'][2]['options'] );
} );

test( 'Posts 透传外壳 hash 参数到 module_data.param，刷新页面恢复筛选', function (): void {
	$module = new Posts( permissionFunctionFixture( array( 'author' ) )[1] );

	// render() 的 query 即外壳从 hash 解析后经 wkr_ajax_embed 传来的参数。
	// hash 里塞 author 也不能改变查询对象：服务端恒覆盖为当前用户（此处未解析身份，为 0）。
	$html = $module->render(
		array(),
		array( 'status' => 'draft', 'paged' => '3', 'orderby' => 'total_views', 'author' => '999' )
	);

	assertSame( 1, preg_match( '/var module_data = (\{.*?\});/s', $html, $match ) );
	$data = json_decode( $match[1], true );

	assertSame( 'draft', $data['param']['status'] );
	assertSame( '3', $data['param']['paged'] );
	assertSame( 'total_views', $data['param']['orderby'] );
	// context 与 author 均由服务端固定，不受 hash 里同名参数影响。
	assertSame( 'admin', $data['param']['context'] );
	assertSame( 0, $data['param']['author'], 'hash 里的 author=999 应被当前用户覆盖' );
} );

test( 'Posts 已进入面板菜单，id 由类名约定为 posts', function (): void {
	assertSame( 'posts', Posts::getModulePath() );

	$classes = DashboardMenu::coreClasses();
	assertTrue( in_array( Posts::class, $classes, true ) );

	$item = Posts::getMenuItem();
	assertSame( 'posts', $item['id'] );
	assertTrue( is_string( $item['group'] ) && $item['group'] !== '' );
	assertSame( 'file-lines', $item['icon'] );
} );

test( '面板外壳在 wkr.js 之后引入 filter.js，Filter 基类可被模块脚本继承', function (): void {
	$html = (string) file_get_contents( dirname( __DIR__ ) . '/dashboard/index.php' );
	$js   = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );
	$base = (string) file_get_contents( dirname( __DIR__ ) . '/assets/filter.js' );

	assertTrue( strpos( $html, '/assets/wkr.js' ) < strpos( $html, '/assets/filter.js' ) );
	assertTrue( str_contains( $base, 'class VueClass' ) );
	assertTrue( str_contains( $base, 'class Filter extends VueClass' ) );
	assertTrue( str_contains( $base, 'function wkr_time_to_string' ) );
	assertTrue( str_contains( $js, 'async function wkr_ajax_modal' ) );
} );

test( 'query/posts 输出插件同形 results/number，缩略图占位且 link 按主题声明生成', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$wpdb     = postsQueryFixture();
	$wpdb->medoo()->insert(
		'posts',
		array( 'ID' => 201, 'post_author' => 7, 'post_status' => 'publish', 'post_title' => 'List row', 'post_name' => 'list-row', 'post_date' => '2026-01-01 00:00:00' )
	);

	// 前端列表查询固定带 omit_content，查询层连 post_content 都不读。
	$body = queryAction( $database, '/api/query/posts', 7, array( 'context' => 'admin', 'omit_content' => 'true' ) );

	assertSame( 200, $body['status'] );
	$data = $body['data'];

	// 原契约不破坏。
	assertTrue( isset( $data['items'], $data['has_more'], $data['page'], $data['per_page'] ) );
	// 插件同形字段。
	assertTrue( isset( $data['results'], $data['number'] ) );
	assertSame( count( $data['items'] ), $data['number'] );
	assertSame( count( $data['items'] ), count( $data['results'] ) );

	$row = $data['results'][0];
	assertSame( 201, (int) $row['ID'] );
	assertSame( '', $row['thumbnail'], '缩略图尚未补齐，先占位空串' );
	assertSame( '/post/201', $row['link'] );
	assertTrue( is_array( $row['terms'] ) );
	assertFalse( array_key_exists( 'post_content', $row ), 'omit_content 开启后不带正文' );
	assertFalse( array_key_exists( 'post_content', $data['items'][0] ), 'items 同受 omit_content 控制' );
} );

test( 'query/posts 归一化「全部」哨兵值：status=any 交给上下文、post_type=any 展开为全部声明类型', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$wpdb     = postsQueryFixture();
	$wpdb->medoo()->insert(
		'posts',
		array( 'ID' => 202, 'post_author' => 7, 'post_status' => 'draft', 'post_title' => 'Draft row', 'post_date' => '2026-01-02 00:00:00' )
	);

	$body = queryAction(
		$database,
		'/api/query/posts',
		7,
		array( 'context' => 'admin', 'status' => 'any', 'post_type' => 'any' )
	);

	assertSame( 200, $body['status'] );
	assertSame( 1, $body['data']['number'] );
	assertSame( 202, (int) $body['data']['results'][0]['ID'] );
} );

test( 'query/posts post_type=any 由查询层识别，查到全部类型而非只查 post', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$wpdb     = postsQueryFixture();
	$medoo    = $wpdb->medoo();

	// author 限定为 7，隔离 fixture 自带的其他作者行；三种类型各插一条。
	foreach ( array( 211 => 'post', 212 => 'page', 213 => 'radio' ) as $id => $type ) {
		$medoo->insert(
			'posts',
			array( 'ID' => $id, 'post_author' => 7, 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Any row ' . $id, 'post_date' => '2026-01-01 00:00:00' )
		);
	}

	$body = queryAction( $database, '/api/query/posts', 7, array( 'context' => 'admin', 'post_type' => 'any' ) );

	assertSame( 200, $body['status'] );
	assertSame( 3, $body['data']['number'], 'any 应查到全部类型，而非只查 post' );
} );

test( 'query/posts revision 具体类型带 status=inherit 可查（类型本身不设白名单）', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$wpdb     = postsQueryFixture();
	$wpdb->medoo()->insert(
		'posts',
		array( 'ID' => 203, 'post_author' => 7, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_title' => 'Revision row', 'post_date' => '2026-01-03 00:00:00' )
	);

	$body = queryAction(
		$database,
		'/api/query/posts',
		7,
		array( 'context' => 'admin', 'post_type' => 'revision', 'status' => 'inherit' )
	);

	assertSame( 200, $body['status'] );
	assertSame( 203, (int) $body['data']['results'][0]['ID'] );
} );

test( 'query/posts 浏览量排序：语义值经默认钩子 JOIN 统计表按 views 倒序', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$wpdb     = postsQueryFixture();
	$medoo = $wpdb->medoo();

	foreach ( array( 301 => 10, 302 => 500 ) as $id => $views ) {
		$medoo->insert(
			'posts',
			array( 'ID' => $id, 'post_author' => 7, 'post_status' => 'publish', 'post_title' => 'View row ' . $id, 'post_name' => 'view-row-' . $id, 'post_date' => '2026-01-01 00:00:00' )
		);
		$medoo->insert( 'wnd_analyses', array( 'post_id' => $id, 'total_views' => $views ) );
	}

	$body = queryAction(
		$database,
		'/api/query/posts',
		7,
		array( 'context' => 'admin', 'orderby' => 'total_views' )
	);

	assertSame( 200, $body['status'] );
	assertSame( 302, (int) $body['data']['results'][0]['ID'], '浏览量高的排在前面' );
	assertSame( 301, (int) $body['data']['results'][1]['ID'] );
} );

test( '状态筛选按面板 param 查询：draft 不再被公开白名单拒绝返回 400', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$wpdb     = postsQueryFixture();
	$wpdb->medoo()->insert(
		'posts',
		array( 'ID' => 203, 'post_author' => 7, 'post_status' => 'draft', 'post_title' => 'Draft filter row', 'post_name' => 'draft-filter-row', 'post_date' => '2026-01-03 00:00:00' )
	);

	// 复现前端链路：wkr_query('posts', module_data.param + 选中的 status)。
	$param = array( 'status' => 'draft', 'context' => 'admin' );
	$body  = queryAction( $database, '/api/query/posts', 7, $param );

	assertSame( 200, $body['status'] );
	assertSame( 203, (int) $body['data']['results'][0]['ID'] );
	assertSame( 'draft', $body['data']['results'][0]['post_status'] );
} );
