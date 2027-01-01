<?php
declare( strict_types=1 );

use App\Api\Module\Post\PostForm;
use App\Auth\Auth;
use App\Auth\Token;
use App\DB\Database;
use App\DB\Table\Posts;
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
	$theme    = wkrTestThemeName( 'post-form-theme-test' );
	$themeDir = wkrTestThemeRoot( 'post-form-theme-test' ) . '/Api/ModuleVue/post';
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

test( '前端组件层：post-form.js 复用 VueClass，提交走 post/insert 结构化分区，上传走统一票据直传', function (): void {
	$headAssets = (string) file_get_contents( dirname( __DIR__ ) . '/src/Function/frontend.php' );
	$js         = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( strpos( $headAssets, '/assets/filter.js' ) < strpos( $headAssets, '/assets/post-form.js' ) );
	assertTrue( str_contains( $js, 'class PostFormComponent extends VueClass' ) );
	assertTrue( str_contains( $js, 'const MultiLevelDropdown' ) );
	assertTrue( str_contains( $js, 'const TagsInput' ) );
	assertTrue( str_contains( $js, "action = 'post/insert'" ) );
	assertTrue( str_contains( $js, 'wkr_query(' ) );
	assertTrue( str_contains( $js, 'wkr_action(' ) );
	assertTrue( str_contains( $js, "this.addTag( existing || { name: term, value: term } )" ), '自由输入的新标签不再被丢弃' );
	assertTrue( str_contains( $js, 'wkr_upload_attachment(' ) );
} );

test( '缩略图组件不注入 CSS，裁剪预览按视口缩小', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );
	$start = strpos( $js, 'const ThumbnailCard' );
	$end = strpos( $js, 'const FileUploader' );
	$card = substr( $js, $start, $end - $start );

	assertFalse( str_contains( $card, 'injectStyles' ) );
	assertFalse( str_contains( $card, 'style.textContent' ) );
	assertFalse( str_contains( $card, '.thumbnail-img' ) );
	assertFalse( str_contains( $card, '.cropper-container' ) );
	assertTrue( str_contains( $card, 'createCropSource' ) );
	assertTrue( str_contains( $card, 'Math.min( 800, window.innerWidth * 0.85 )' ) );
	assertTrue( str_contains( $card, 'Math.min( 600, window.innerHeight * 0.55 )' ) );
	assertTrue( str_contains( $card, 'is-flex is-align-items-center is-justify-content-center is-clickable' ) );
	assertTrue( str_contains( $card, 'max-height: 60vh' ) );
} );

test( '富文本编辑器每次挂载分配独立 ID，跨模块共用全局序号避免撞 TinyMCE 注册表', function (): void {
	$postFormJs = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );
	$formBuilderJs = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );
	$sharedIdExpr = "editorId: 'wkr-rich-editor-' + ( window.__wkrRichEditorSeq = ( window.__wkrRichEditorSeq || 0 ) + 1 )";

	assertTrue( str_contains( $postFormJs, $sharedIdExpr ) );
	assertTrue( str_contains( $formBuilderJs, $sharedIdExpr ) );
	assertFalse( str_contains( $postFormJs, 'let richEditorSequence = 0;' ) );
	assertFalse( str_contains( $formBuilderJs, 'let wkrRichEditorSeq = 0;' ) );
	assertTrue( str_contains( $postFormJs, "const selector = '#' + this.editorId;" ) );
	assertTrue( str_contains( $postFormJs, ':id="editorId"' ) );
	assertFalse( str_contains( $postFormJs, 'id="rich-editor"' ) );
	assertFalse( str_contains( $postFormJs, 'tinymce.activeEditor.destroy()' ) );
} );

test( 'get_data 从 hash 单独读 type，不被 module_data 的 post_type 遮蔽', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( str_contains( $js, 'const hashParams = wkr_get_hash_params();' ) );
	assertTrue( str_contains( $js, 'const requestedType = hashParams.type || hashParams.post_type || false;' ), '请求类型只读 hash，type 优先' );
	assertFalse( str_contains( $js, 'const requestedType = props.post_type || props.type || false;' ), '不再从合并了 module_data 的 props 取类型' );
	// 弹窗内嵌复用：带 post_id 时列表 hash 的 post_type 筛选不拦表单装载。
	assertTrue( str_contains( $js, 'postId === 0 && requestedType && requestedType !== this.current_type' ), '编辑既有文章不受 hash 类型筛选干扰' );
} );

test( '原文已有待审副本时展示提示与副本编辑链接', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( str_contains( $js, "String( error.errors.revision_edit_url || '' )" ), '从错误里读后端回传的完整链接' );
	assertFalse( str_contains( $js, "'?module=post/post-form&post_id=' + revisionId" ), '前端不拼链接形式' );

	$modulePhp = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/Module/Post/PostForm.php' );
	assertTrue( str_contains( $modulePhp, "( 'Re-edit', 'wkr' )" ), '链接文案走 i18n 下发' );

	$template = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/post/post-form-post.vue' );
	assertTrue( str_contains( $template, '<a :href="revisionEditLink" target="_blank">{{ i18n.reedit }}</a>' ), '版本编辑链接用独立字段，不占用 link' );
} );

test( '保存成功后展示后端回传的详情链接', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( str_contains( $js, 'this.link = ( result && result.post_url ) || ' ), '详情链接取后端回传的 post_url' );

	$modulePhp = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/Module/Post/PostForm.php' );
	assertTrue( str_contains( $modulePhp, "( 'View post', 'wkr' )" ), '查看文章文案走 i18n 下发' );

	$template = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/post/post-form-post.vue' );
	assertTrue( str_contains( $template, '<a :href="link" target="_blank">{{ i18n.viewPost }}</a>' ), '详情链接独立于 revision 链接' );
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

test( '缩略图绑定 Edit 下发的 URL，不把附件 ID 当 URL', function (): void {
	$postVue = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/post/post-form-post.vue' );

	assertFalse( str_contains( $postVue, ':thumbnail="meta._thumbnail_id' ) );
	assertTrue( str_contains( $postVue, ':thumbnail="thumbnail"' ) );
	// 与插件一致：缩略图组件只收单向 prop，不回传附件 ID；ID 由后端上传时写入 meta。
	assertFalse( str_contains( $postVue, '@update:attachment-id' ) );
	assertFalse( str_contains( $postVue, '@update:thumbnail' ) );
} );

test( '表单模板用 kebab-case 传 prop，post_parent 能映射到组件的 postParent', function (): void {
	$postVue = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/post/post-form-post.vue' );

	assertTrue( str_contains( $postVue, ':post-parent="post.ID" meta-key="_thumbnail_id"' ) );
	assertTrue( str_contains( $postVue, ':post-parent="post.ID" :price="meta.price || 0" :file-id="file_id" :file-url="file_url"' ) );
	assertFalse( str_contains( $postVue, ':post_parent=' ) );
	assertFalse( str_contains( $postVue, 'meta_key=' ) );
	assertFalse( str_contains( $postVue, ':file_id=' ) );
	assertFalse( str_contains( $postVue, ':file_url=' ) );
} );

test( '缩略图按展示尺寸同比裁剪：模板下发 crop 尺寸，组件在尺寸/比例不符时启用 Cropper', function (): void {
	$postVue = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/post/post-form-post.vue' );
	$js      = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( str_contains( $postVue, ':crop-width="400" :crop-height="300"' ) );
	assertTrue( str_contains( $js, 'cropWidth: { type: Number, default: 300 }' ) );
	assertTrue( str_contains( $js, 'cropHeight: { type: Number, default: 300 }' ) );
	// 同比且未超裁剪尺寸时直传，否则进入裁剪。
	assertTrue( str_contains( $js, 'const sameRatio = Math.abs( image.width / image.height - this.imgWidth / this.imgHeight ) < 0.01' ) );
	assertTrue( str_contains( $js, 'const withinSize = image.width <= this.cropWidth && image.height <= this.cropHeight' ) );
	assertTrue( str_contains( $js, 'this.openCropper( this.createCropSource( image, dataUrl ) ).catch(' ) );
	assertTrue( str_contains( $js, 'new Cropper( this.$refs.cropImage' ) );
	assertTrue( str_contains( $js, 'aspectRatio: this.imgWidth / this.imgHeight' ) );
	assertTrue( str_contains( $js, 'width: this.cropWidth,' ) );
	assertTrue( str_contains( $js, 'height: this.cropHeight,' ) );
	assertTrue( str_contains( $js, '/assets/lib/cropper/cropper.min.js' ) );
	assertTrue( str_contains( $js, 'image/webp' ) );
	// 裁剪输出作为 blob 立即预览；预览状态留在组件内部，不回传附件 ID。
	assertTrue( str_contains( $js, 'URL.createObjectURL( blob )' ) );
	assertTrue( str_contains( $js, 'this.previewUrl = blob ? URL.createObjectURL( blob )' ) );
	assertFalse( str_contains( $js, 'update:attachmentId' ) );
	assertFalse( str_contains( $js, 'update:thumbnail' ) );
} );

test( '裁剪库 CSS 加载失败会中断并提示，不再让 Promise 永久挂起', function (): void {
	$wkr = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );
	$js  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( str_contains( $wkr, 'function wkr_load_style( href )' ) );
	assertTrue( str_contains( $wkr, 'link.onerror = () => reject(' ) );
	assertTrue( str_contains( $js, 'this.openCropper( this.createCropSource( image, dataUrl ) ).catch( ( error ) => {' ) );
	assertTrue( str_contains( $js, "'Failed to load cropper'" ) );
} );

test( '付费文件输入框用实例唯一 ID，同页多个 FileUploader 不会串位', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( str_contains( $js, 'let fileUploaderSeq = 0;' ) );
	assertTrue( str_contains( $js, "inputId: 'wkr-file-' + fileUploaderSeq" ) );
	assertTrue( str_contains( $js, ':id="inputId"' ) );
	assertTrue( str_contains( $js, ':for="inputId"' ) );
	assertFalse( str_contains( $js, 'paid-file-component' ) );
} );

test( '付费文件删除按钮调 attachment/delete，成功后清空本地 fileId/fileUrl', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( str_contains( $js, 'async deleteFile()' ) );
	assertTrue( str_contains( $js, "wkr_action( 'attachment/delete'" ) );
	assertTrue( str_contains( $js, 'file_id: this.currentId' ) );
	assertTrue( str_contains( $js, "\t\t\t\tthis.currentId = 0;" ) );
	assertTrue( str_contains( $js, "\t\t\t\tthis.currentUrl = '';" ) );
	assertTrue( str_contains( $js, '<a class="delete is-medium" @click="deleteFile()" title="Delete"></a>' ) );
	assertTrue( str_contains( $js, 'v-show="currentId"' ) );
	// 插件组件不回传附件 ID/URL；非空转链。
	assertFalse( str_contains( $js, "update:fileId" ) );
	assertFalse( str_contains( $js, "update:fileUrl" ) );
} );

test( '未覆写的 meta / wnd_meta / term 分区返回 null，避免空分区被后端误判', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	assertTrue( str_contains( $js, 'get_meta_data() {' ) );
	assertTrue( str_contains( $js, 'get_wnd_meta_data() {' ) );
	assertTrue( str_contains( $js, 'get_term_data() {' ) );
	assertTrue( str_contains( $js, "\t\treturn null;" ) );
} );

test( 'posts 列表的 New/Edit 打开 post-form 模块，Status 经弹窗加载状态表单', function (): void {
	$vue = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/posts.vue' );

	assertTrue( str_contains( $vue, 'open_post_form(0)' ) );
	assertTrue( str_contains( $vue, 'open_post_form(item.ID)' ) );
	assertTrue( str_contains( $vue, "{ module: 'post/post-form'" ) );
	assertTrue( str_contains( $vue, 'wkr_update_url_hash(' ) );
	assertTrue( str_contains( $vue, "ajax_modal('post/post-status-form'" ) );
	assertTrue( str_contains( $vue, "addEventListener('wkr:post-status-changed'" ) );
} );

test( '弹窗壳：wkr_ajax_modal 走 wkr_ajax_embed 到 modal-entry，关闭按钮与遮罩复位', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );

	assertTrue( str_contains( $js, 'function wkr_reset_modal()' ) );
	assertTrue( str_contains( $js, "wkr_ajax_embed( '#modal .modal-entry', modulePath, params )" ) );
	assertTrue( str_contains( $js, "classList.contains( 'modal-close' )" ) );
	assertTrue( str_contains( $js, "classList.contains( 'modal-background' )" ) );
} );

test( '状态表单模块：下发可写状态与当前状态，提交走 post/update-status', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );
	$postId   = ( new Posts() )->insert( array(
		'post_title'  => 'Status target',
		'post_author' => 7,
		'post_type'   => 'post',
		'post_status' => 'draft',
	) );

	$body = postFormDispatch( $database, '/api/module/post/post-status-form', 7, array( 'post_id' => (string) $postId ) );

	assertSame( 200, $body['status'] );
	assertSame( 'html', $body['data']['type'] );
	assertTrue( str_contains( $body['data']['structure'], 'id="post-status-form-app"' ) );
	assertTrue( str_contains( $body['data']['structure'], '"current_status":"draft"' ) );
	assertTrue( str_contains( $body['data']['structure'], '"value":"publish"' ) );

	$vue = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/ModuleVue/post/post-status-form.vue' );
	assertTrue( str_contains( $vue, "wkr_action('post/update-status'" ) );
	assertTrue( str_contains( $vue, "post_status: this.selected" ) );
	assertTrue( str_contains( $vue, "wkr:post-status-changed" ) );
} );

test( '状态表单模块：匿名被挡 401，无 ID 返回 422', function (): void {
	$database = postActionFixture( array( 7 => array( 'author' ) ) );

	$anonymous = postFormDispatch( $database, '/api/module/post/post-status-form', null, array( 'post_id' => '1' ) );
	assertSame( 401, $anonymous['status'] );

	$missingId = postFormDispatch( $database, '/api/module/post/post-status-form', 7 );
	assertSame( 422, $missingId['status'] );
} );

test( '模块本身不注册钩子', function (): void {
	$module = (string) file_get_contents( dirname( __DIR__ ) . '/src/Api/Module/Post/PostForm.php' );

	assertFalse( str_contains( $module, 'apply_filters' ) );
} );
