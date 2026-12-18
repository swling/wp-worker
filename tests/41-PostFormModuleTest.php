<?php
declare( strict_types=1 );

use App\Api\Module\Post\PostForm;
use App\Auth\Auth;
use App\Auth\Token;
use App\DB\Database;
use App\Http\Request;
use App\Router;

/**
 * post form 移植：按内容类型加载表单、默认 post 表单兜底、主题覆盖优先。
 * 与插件 Wnd_Post_Form_Vue / form-vue.js 同形，数据层改用项目 structured 分区接口。
 */

/**
 * 以指定身份 GET 模块，返回解析后的响应信封。
 *
 * @param Database               $database 已建库的数据库
 * @param string                 $path     模块路径
 * @param ?int                   $userId   登录用户 ID，null 为匿名
 * @param array<string, mixed>   $query    查询参数
 * @return array<string, mixed>
 */
function postFormDispatch( Database $database, string $path, ?int $userId, array $query = array() ): array {
	$backupServer = $_SERVER;
	$backupGet    = $_GET;
	$backupCookie = $_COOKIE;

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = $path;
	unset( $_SERVER['HTTP_AUTHORIZATION'] );
	$_GET    = $query;
	$_COOKIE = array();
	if ( $userId !== null ) {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Token::signToken( $userId );
	}

	try {
		$request = Request::fromGlobals();
		Auth::clearCurrentUser();
		Auth::resolveUser( $request, $database );
		$response = ( new Router( $database ) )->dispatch( $request );

		$level = error_reporting( 0 );
		ob_start();
		$response->send();
		$raw = (string) ob_get_clean();
		error_reporting( $level );

		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : array();
	} finally {
		$_SERVER = $backupServer;
		$_GET    = $backupGet;
		$_COOKIE = $backupCookie;
	}
}

test( 'post-form 模块：Router 命中后返回 module_data + 自挂载模板（默认 post 表单兜底）', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$body     = postFormDispatch( $database, '/api/module/post/post-form', 7 );

	assertSame( 200, $body['status'] );
	assertSame( 'html', $body['data']['type'] );
	assertSame( '/api/module/post/post-form', $body['data']['request_url'] );
	assertTrue( str_contains( $body['data']['structure'], 'var module_data = ' ) );
	assertTrue( str_contains( $body['data']['structure'], 'id="app-post-form"' ) );
	assertTrue( str_contains( $body['data']['structure'], 'data-form-fallback="1"' ) );
	assertTrue( str_contains( $body['data']['structure'], 'class DefaultPostEditor extends PostFormComponent' ) );
	assertTrue( str_contains( $body['data']['structure'], 'wkr_mount_vue' ) );

	$structure = $body['data']['structure'];
	assertTrue( preg_match( '/var module_data = (\{.*?\});/s', $structure, $match ) === 1 );
	$data = json_decode( $match[1], true );
	assertSame( 'post', $data['post_type'] );
	assertSame( 0, $data['post_id'] );
} );

test( 'post-form 匿名返回 401（编辑装载接口同口径）', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$body     = postFormDispatch( $database, '/api/module/post/post-form', null );

	assertSame( 401, $body['status'] );
	assertSame( 'unauthorized', $body['error']['code'] );
} );

test( 'page 类型加载 post/post-form-page.vue 专用表单，覆盖默认 post 表单', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$body     = postFormDispatch( $database, '/api/module/post/post-form', 7, array( 'post_type' => 'page' ) );

	assertSame( 200, $body['status'] );
	assertTrue( str_contains( $body['data']['structure'], 'data-form-type="page"' ) );
	assertTrue( str_contains( $body['data']['structure'], 'class PagePostEditor extends PostFormComponent' ) );
	assertFalse( str_contains( $body['data']['structure'], 'data-form-fallback="1"' ) );
} );

test( '带 post_id 时按文章真实类型选模板，不依赖请求里的 post_type', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array(
			array(
				'ID'          => 501,
				'post_author' => 7,
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_title'  => 'My page',
			),
		)
	);
	$body = postFormDispatch( $database, '/api/module/post/post-form', 7, array( 'post_id' => '501' ) );

	assertSame( 200, $body['status'] );
	assertTrue( str_contains( $body['data']['structure'], 'data-form-type="page"' ) );

	$structure = $body['data']['structure'];
	assertTrue( preg_match( '/var module_data = (\{.*?\});/s', $structure, $match ) === 1 );
	$data = json_decode( $match[1], true );
	assertSame( 501, $data['post_id'] );
	assertSame( 'page', $data['post_type'] );
} );

test( '未声明专用模板的类型落到默认 post 表单；主题同名模板优先', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );

	// 无专用模板时 radio 走默认 post 表单。
	$fallback = postFormDispatch( $database, '/api/module/post/post-form', 7, array( 'post_type' => 'radio' ) );
	assertSame( 200, $fallback['status'] );
	assertTrue( str_contains( $fallback['data']['structure'], 'data-form-fallback="1"' ) );

	// 主题放一份 radio 专用模板后，同类型改走主题模板（主题优先于核心默认）。
	$theme    = 'post-form-theme-test';
	$themeDir = WKR_ROOT . '/themes/' . $theme . '/Api/ModuleVue/post';
	mkdir( $themeDir, 0777, true );
	// 临时主题也要声明 radio，否则内容模型不认这个类型，模块会被类型门禁挡下。
	file_put_contents( dirname( $themeDir, 3 ) . '/config.php', "<?php\nreturn [ 'post_types' => [ 'radio' => [ 'url_identifier' => 'id', 'url_prefix' => 'radio' ] ] ];\n" );
	file_put_contents( $themeDir . '/post-form-radio.vue', '<div id="app-post-form" data-theme-form="radio"></div>' );

	$previous = $_SERVER['WKR_THEME'] ?? null;
	$_SERVER['WKR_THEME'] = $theme;

	try {
		$override = postFormDispatch( $database, '/api/module/post/post-form', 7, array( 'post_type' => 'radio' ) );
		assertSame( 200, $override['status'] );
		assertTrue( str_contains( $override['data']['structure'], 'data-theme-form="radio"' ) );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
		unlink( $themeDir . '/post-form-radio.vue' );
		unlink( dirname( $themeDir, 3 ) . '/config.php' );
		rmdir( $themeDir );
		rmdir( dirname( $themeDir ) );
		rmdir( dirname( $themeDir, 2 ) );
		rmdir( dirname( $themeDir, 3 ) );
	}
} );

test( 'module_data.taxonomies 按 post_type 声明下发（含层级标记与翻译入口）', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$module   = new PostForm( $database );
	$html     = $module->render( array( 'post_type' => 'radio' ), array(), true );

	assertTrue( preg_match( '/var module_data = (\{.*?\});/s', $html, $match ) === 1 );
	$data = json_decode( $match[1], true );
	$names = array_column( $data['taxonomies'], 'name' );

	assertContains( 'country', $names );
	assertContains( 'genre', $names );
	assertFalse( in_array( 'category', $names, true ), 'category 只关联 post' );
	assertFalse( in_array( 'post_tag', $names, true ), 'radio 未声明 post_tag' );

	// hierarchical 来自分类法声明：country/genre 非层级走 TagsInput。
	$flags = array_column( $data['taxonomies'], 'hierarchical', 'name' );
	assertFalse( $flags['country'] );
	assertFalse( $flags['genre'] );

	foreach ( $data['taxonomies'] as $taxonomy ) {
		assertTrue( is_string( $taxonomy['label'] ) );
		assertTrue( is_bool( $taxonomy['hierarchical'] ) );
	}
} );

test( '前端组件层：post-form.js 复用 VueClass，提交走 post/insert 结构化分区，上传留 TODO', function (): void {
	$shell = (string) file_get_contents( dirname( __DIR__ ) . '/dashboard/index.php' );
	$js    = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( strpos( $shell, '/assets/filter.js' ) < strpos( $shell, '/assets/post-form.js' ) );
	assertTrue( str_contains( $js, 'class PostFormComponent extends VueClass' ) );
	assertTrue( str_contains( $js, 'const MultiLevelDropdown' ) );
	assertTrue( str_contains( $js, 'const TagsInput' ) );
	assertTrue( str_contains( $js, "action = 'post/insert'" ) );
	assertTrue( str_contains( $js, 'wkr_query(' ) );
	assertTrue( str_contains( $js, 'wkr_action(' ) );
	assertTrue( str_contains( $js, "this.addTag( existing || { name: term, value: term } )" ), '自由输入的新标签不再被丢弃' );
	assertTrue( str_contains( $js, 'TODO: file upload' ) );
} );

test( 'get_data 从 hash 单独读 type，不被 module_data 的 post_type 遮蔽', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( str_contains( $js, 'const hashParams = wkr_get_hash_params();' ) );
	assertTrue( str_contains( $js, 'const requestedType = hashParams.type || hashParams.post_type || false;' ), '请求类型只读 hash，type 优先' );
	assertFalse( str_contains( $js, 'const requestedType = props.post_type || props.type || false;' ), '不再从合并了 module_data 的 props 取类型' );
} );

test( '外壳 hash 路由照搬插件：post-form 不参与模块去重，hash 变化一律重新 embed', function (): void {
	$shell = (string) file_get_contents( dirname( __DIR__ ) . '/dashboard/dashboard.js' );

	assertTrue( str_contains( $shell, "const POST_FORM_MODULE = 'post/post-form';" ) );
	assertTrue( str_contains( $shell, 'if ( modulePath === this.current && modulePath !== POST_FORM_MODULE )' ), '模块未变才 return，post-form 例外' );
	assertFalse( str_contains( $shell, 'nextType' ), '不在外壳嗅探 type/post_type 参数' );
} );

test( '加载失败不显示空表单：data_ready 仅成功置真，两份模板按它渲染', function (): void {
	$js      = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );
	$postVue = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/post/post-form-post.vue' );
	$pageVue = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/post/post-form-page.vue' );

	assertTrue( str_contains( $js, 'data_ready: false' ) );
	assertTrue( str_contains( $js, 'this.data_ready = false;' ) );
	assertTrue( str_contains( $js, 'this.data_ready = true;' ) );
	assertTrue( str_contains( $postVue, 'v-if="data_ready"' ) );
	assertTrue( str_contains( $pageVue, 'v-if="data_ready"' ) );
	assertFalse( str_contains( $postVue, 'v-if="!loading"' ) );
	assertFalse( str_contains( $pageVue, 'v-if="!loading"' ) );
} );

test( '缩略图不做 ID 当 URL 的伪绑定，媒体层未实现时显示占位', function (): void {
	$postVue = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/post/post-form-post.vue' );

	assertFalse( str_contains( $postVue, ':thumbnail="meta._thumbnail_id' ) );
	assertTrue( str_contains( $postVue, '<thumbnail-card :img-width="80" :img-height="60"></thumbnail-card>' ) );
} );

test( '未覆写的 term 分区返回 null，避免空数组被后端当成显式清空', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( str_contains( $js, 'get_term_data() {' ) );
	assertTrue( str_contains( $js, "\t\treturn null;" ) );
} );

test( 'posts 列表的 New/Edit 打开 post-form 模块，Status/Info 仍走弹窗 TODO', function (): void {
	$vue = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/posts.vue' );

	assertTrue( str_contains( $vue, 'open_post_form(0)' ) );
	assertTrue( str_contains( $vue, 'open_post_form(item.ID)' ) );
	assertTrue( str_contains( $vue, "{ module: 'post/post-form'" ) );
	assertTrue( str_contains( $vue, 'wkr_update_url_hash(' ) );
	assertTrue( str_contains( $vue, "ajax_modal('post/wnd_post_status_form'" ) );
} );

test( '模块本身不注册钩子', function (): void {
	$module = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/Module/Post/PostForm.php' );

	assertFalse( str_contains( $module, 'apply_filters' ) );
} );
