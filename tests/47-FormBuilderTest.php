<?php
declare( strict_types=1 );

use App\Form\FormBuilder;

/**
 * 通用表单生成器回归：字段声明、全量类型、payload 分区与结构产出。
 */

test( 'FormBuilder：默认水平表单与自动生成 id', function (): void {
	$structure = ( new FormBuilder() )->getStructure();

	assertTrue( $structure['attrs']['is-horizontal'] );
	assertTrue( str_starts_with( $structure['attrs']['id'], 'wkr-form-' ) );
	assertSame( array(), $structure['fields'] );
} );

test( 'FormBuilder：setVertical 关闭水平布局', function (): void {
	$builder = new FormBuilder( 'my-form' );
	$builder->setVertical();
	$structure = $builder->getStructure();

	assertSame( 'my-form', $structure['attrs']['id'] );
	assertFalse( $structure['attrs']['is-horizontal'] );
} );

test( 'FormBuilder：基础输入类型全量声明正确', function (): void {
	$builder = new FormBuilder();
	$builder->addText( array( 'name' => 'a' ) );
	$builder->addNumber( array( 'name' => 'b' ) );
	$builder->addEmail( array( 'name' => 'c' ) );
	$builder->addPassword( array( 'name' => 'd' ) );
	$builder->addUrl( array( 'name' => 'e' ) );
	$builder->addColor( array( 'name' => 'f' ) );
	$builder->addDate( array( 'name' => 'g' ) );
	$builder->addRange( array( 'name' => 'h' ) );
	$builder->addTel( array( 'name' => 'i' ) );

	$types = array_column( $builder->getStructure()['fields'], 'type' );
	assertSame(
		array( 'text', 'number', 'email', 'password', 'url', 'color', 'date', 'range', 'tel' ),
		$types
	);
} );

test( 'FormBuilder：选择、文本域与复杂组件类型全量声明正确', function (): void {
	$builder = new FormBuilder();
	$builder->addTextarea( array( 'name' => 'a' ) );
	$builder->addSelect( array( 'name' => 'b' ) );
	$builder->addRadio( array( 'name' => 'c' ) );
	$builder->addCheckbox( array( 'name' => 'd' ) );
	$builder->addRichText( array( 'name' => 'e' ) );
	$builder->addImageUpload( array( 'name' => 'i' ) );
	$builder->addHidden( array( 'name' => 'hidden_key', 'value' => 'v' ) );
	$builder->addHtml( '<hr>' );
	$builder->addStep( 'Step 1' );

	$types = array_column( $builder->getStructure()['fields'], 'type' );
	assertSame(
		array( 'textarea', 'select', 'radio', 'checkbox', 'richtext', 'image_upload', 'hidden', 'html', 'step' ),
		$types
	);
} );

test( 'FormBuilder：字段外壳与 props 分离，数组 value 生成端给对形状', function (): void {
	$builder = new FormBuilder();
	$builder->addCheckbox( array( 'name' => 'tags', 'label' => 'Tags' ) );
	$builder->addText( array( 'name' => 'title', 'props' => array( 'placeholder' => 'Title' ) ) );
	$fields = $builder->getStructure()['fields'];

	assertSame( 'Tags', $fields[0]['label'] );
	assertSame( array(), $fields[0]['value'] );
	assertFalse( $fields[0]['required'] );
	assertSame( array(), $fields[0]['props'] );
	assertFalse( array_key_exists( 'data', $fields[0] ) );
	assertFalse( array_key_exists( 'checked', $fields[0] ) );
	assertSame( '', $fields[0]['icon_left'] );
	assertSame( '', $fields[0]['size'] );
	assertSame( array( 'placeholder' => 'Title' ), $fields[1]['props'] );
	assertFalse( array_key_exists( 'placeholder', $fields[1] ) );
} );

test( 'FormBuilder：未声明 placeholder 时用 label 兜底，显式声明优先', function (): void {
	$builder = new FormBuilder();
	$builder->addText( array( 'name' => 'a', 'label' => 'Name' ) );
	$builder->addText( array( 'name' => 'b', 'label' => 'Site', 'props' => array( 'placeholder' => 'https://' ) ) );
	$builder->addSelect( array( 'name' => 'type', 'label' => 'Type' ) );
	$builder->addTextarea( array( 'name' => 'bio', 'label' => 'Bio' ) );
	$builder->addImageUpload( array( 'name' => 'avatar', 'label' => 'Avatar' ) );
	$builder->addHidden( array( 'name' => 'id', 'label' => 'Id' ) );
	$builder->addColor( array( 'name' => 'color', 'label' => 'Color' ) );
	$builder->addDate( array( 'name' => 'date', 'label' => 'Date' ) );
	$builder->addRange( array( 'name' => 'range', 'label' => 'Range' ) );
	$builder->addRadio( array( 'name' => 'radio', 'label' => 'Radio' ) );
	$builder->addRichtext( array( 'name' => 'content', 'label' => 'Content' ) );
	$fields = $builder->getStructure()['fields'];

	assertSame( 'Name', $fields[0]['props']['placeholder'] );
	assertSame( 'https://', $fields[1]['props']['placeholder'] );
	assertSame( 'Type', $fields[2]['props']['placeholder'] );
	assertSame( 'Bio', $fields[3]['props']['placeholder'] );
	foreach ( array( 4, 5, 6, 7, 8, 9, 10 ) as $index ) {
		assertFalse( array_key_exists( 'placeholder', $fields[ $index ]['props'] ) );
	}
} );

test( 'FormBuilder：必填字段的 placeholder 加星号且不重复', function (): void {
	$builder = new FormBuilder();
	$builder->addText( array( 'name' => 'a', 'label' => 'Name', 'required' => true ) );
	$builder->addText( array( 'name' => 'b', 'label' => 'Phone', 'required' => true, 'props' => array( 'placeholder' => '138...' ) ) );
	$builder->addText( array( 'name' => 'c', 'label' => 'Code', 'required' => true, 'props' => array( 'placeholder' => '* Code' ) ) );
	$builder->addText( array( 'name' => 'd', 'label' => 'Optional' ) );
	$fields = $builder->getStructure()['fields'];

	assertSame( '* Name', $fields[0]['props']['placeholder'] );
	assertSame( '* 138...', $fields[1]['props']['placeholder'] );
	assertSame( '* Code', $fields[2]['props']['placeholder'] );
	assertSame( 'Optional', $fields[3]['props']['placeholder'] );
} );

test( 'FormBuilder：bulma 样式外壳字段透传', function (): void {
	$builder = new FormBuilder();
	$builder->addText( array(
		'name'        => 'amount',
		'label'       => 'Amount',
		'size'        => 'is-small',
		'help'        => 'Enter amount',
		'help_class'  => 'is-muted',
		'icon_left'   => 'fa-solid fa-dollar',
		'icon_right'  => 'fa-solid fa-check',
		'addon_left'  => '<button>USD</button>',
		'addon_right' => '<button>OK</button>',
	) );
	$field = $builder->getStructure()['fields'][0];

	assertSame( 'is-small', $field['size'] );
	assertSame( 'Enter amount', $field['help'] );
	assertSame( 'is-muted', $field['help_class'] );
	assertSame( 'fa-solid fa-dollar', $field['icon_left'] );
	assertSame( 'fa-solid fa-check', $field['icon_right'] );
	assertSame( '<button>USD</button>', $field['addon_left'] );
	assertSame( '<button>OK</button>', $field['addon_right'] );
	assertSame( array( 'placeholder' => 'Amount' ), $field['props'] );
} );

test( 'FormBuilder：控件尺寸与 label 宽度写入结构', function (): void {
	$builder = new FormBuilder();
	$builder->setSize( 'is-medium' );
	$builder->setLabelWidth( '10rem' );
	$structure = $builder->getStructure();

	assertSame( 'is-medium', $structure['size'] );
	assertSame( '10rem', $structure['label_width'] );
	assertFalse( array_key_exists( 'width', $structure ) );
} );

test( 'FormBuilder：控件尺寸与 label 宽度默认收敛', function (): void {
	$structure = ( new FormBuilder() )->getStructure();

	assertSame( 'is-normal', $structure['size'] );
	assertSame( '8rem', $structure['label_width'] );
} );

test( 'FormBuilder：裸字段标记 bare，不为控件注入 inputType', function (): void {
	$builder = new FormBuilder();
	$builder->addText( array( 'name' => 'a' ) );
	$builder->addHtml( '<hr>' );
	$builder->addStep( 'Step 1' );
	$fields = $builder->getStructure()['fields'];

	assertFalse( $fields[0]['bare'] );
	assertFalse( array_key_exists( 'inputType', $fields[0]['props'] ) );
	assertTrue( $fields[1]['bare'] );
	assertSame( '<hr>', $fields[1]['value'] );
	assertTrue( $fields[2]['bare'] );
	assertSame( 'Step 1', $fields[2]['value'] );
} );

test( 'FormBuilder：payload 分区、提交动作、post_id 与提示写入结构', function (): void {
	$builder = new FormBuilder();
	$builder->setAction( 'user/update-profile' );
	$builder->setPayloadRoot( 'user' );
	$builder->setPostId( 12 );
	$builder->setSubmit( 'Save', 'is-outlined' );
	$builder->setSavedMessage( 'Saved', 'Required' );

	$structure = $builder->getStructure();
	assertSame( 'user/update-profile', $structure['action'] );
	assertSame( 12, $structure['post_id'] );
	assertSame( 'user', $structure['payload_root'] );
	assertSame( 'Save', $structure['submit']['text'] );
	assertSame( 'is-outlined', $structure['submit']['class'] );
	assertSame( 'Saved', $structure['saved_message'] );
	assertSame( 'Required', $structure['required_message'] );
	assertFalse( array_key_exists( 'method', $structure ) );
} );

test( 'FormBuilder：页头与页脚 HTML 写入结构，不进入字段集合', function (): void {
	$builder = new FormBuilder();
	$builder->addText( array( 'name' => 'a' ) );
	$builder->setHeaderHtml( '<p>Header</p>' );
	$builder->setFooterHtml( '<a href="#">Footer</a>' );

	$structure = $builder->getStructure();
	assertSame( '', ( new FormBuilder() )->getStructure()['header_html'] );
	assertSame( '', ( new FormBuilder() )->getStructure()['footer_html'] );
	assertSame( '<p>Header</p>', $structure['header_html'] );
	assertSame( '<a href="#">Footer</a>', $structure['footer_html'] );
	assertSame( 1, count( $structure['fields'] ) );
	assertSame( 'a', $structure['fields'][0]['name'] );
	assertFalse( array_key_exists( 'before_html', $structure ) );
	assertFalse( array_key_exists( 'after_html', $structure ) );
} );

test( 'FormBuilder：分步字段写入结构，不保留插件式前后置 HTML 与脚本注入', function (): void {
	$builder = new FormBuilder();
	$builder->addText( array( 'name' => 'a' ) );
	$builder->addStep( 'Second' );
	$builder->addText( array( 'name' => 'b' ) );

	$structure = $builder->getStructure();
	assertSame( 'step', $structure['fields'][1]['type'] );
	assertSame( 'Second', $structure['fields'][1]['value'] );
	foreach ( array( 'step_index', 'title', 'before_html', 'after_html', 'script', 'method' ) as $key ) {
		assertFalse( array_key_exists( $key, $structure ) );
	}
	$php = (string) file_get_contents( dirname( __DIR__ ) . '/src/Form/FormBuilder.php' );
	assertFalse( str_contains( $php, 'function setTitle' ) );
	assertFalse( str_contains( $php, 'function setExtras' ) );
} );

test( 'FormBuilder：空 type 的字段被忽略', function (): void {
	$builder = new FormBuilder();
	$builder->addField( array( 'name' => 'x' ) );
	$builder->addField( array( 'type' => 'text', 'name' => 'y' ) );

	$fields = $builder->getStructure()['fields'];
	assertSame( 1, count( $fields ) );
	assertSame( 'y', $fields[0]['name'] );
} );

test( '通用渲染器：注册表驱动动态组件，主模板不认识字段类型', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );

	assertTrue( str_contains( $js, 'function _wkr_render_form' ) );
	assertTrue( str_contains( $js, 'const FIELD_CONTROLS' ) );
	assertTrue( str_contains( $js, 'const WkrField' ) );
	assertTrue( str_contains( $js, ':is="control.component"' ) );
	assertTrue( str_contains( $js, 'controlBindings' ) );
	assertTrue( str_contains( $js, 'wkr_action' ) );
	assertTrue( str_contains( $js, 'wkr_format_api_error' ) );
	assertTrue( str_contains( $js, 'wkr_transition_height' ) );
	// 高度过渡必须作用于承载容器 el 本身：wkr_ajax_embed 请求前锁的就是 el，
	// 用 el.parentNode 会过渡到 body，容器卡在锁定的旧高度、表单被裁没。
	assertTrue( preg_match( '/const parent = el;/', $js ) === 1 );
	assertFalse( str_contains( $js, 'const parent = el.parentNode;' ) );
	assertTrue( str_contains( $js, 'nextTick' ) );
	assertTrue( str_contains( $js, 'validateRequired' ) );
	assertTrue( str_contains( $js, 'payload_root' ) );
	// 自包含：通用表单用得上的两个复杂组件在本文件内定义，不引用 post-form.js 的全局 const。
	assertTrue( str_contains( $js, 'const WkrRichEditor' ) );
	assertTrue( str_contains( $js, 'const WkrThumbnailCard' ) );
	foreach ( array( 'DropdownSearch', 'MultiLevelDropdown', 'TagsInput', 'FileUploader', 'PriceInput', 'PaidContent' ) as $removed ) {
		assertFalse( str_contains( $js, $removed ) );
	}
	// 表单外壳全用 bulma 工具类与内联样式，不再往 head 注入全局 style。
	assertFalse( str_contains( $js, 'wkr_inject_form_styles' ) );
	assertFalse( str_contains( $js, 'wkr-form-styles' ) );
	assertFalse( str_contains( $js, 'style.textContent' ) );
	assertTrue( str_contains( $js, 'const WKR_FORM_TEMPLATE' ) );
	// 挂载 options 必须绑定模板，否则 Vue 拿空容器当模板、渲染出空表单。
	assertTrue( preg_match( '/const options\s*=\s*\{[^}]*template:\s*WKR_FORM_TEMPLATE/s', $js ) === 1 );
	assertFalse( str_contains( $js, 'v-else-if' ) );
	assertFalse( str_contains( $js, 'togglePassword' ) );
	assertFalse( str_contains( $js, 'field.data.targets' ) );
	assertFalse( str_contains( $js, 'context.visible' ) );
	assertFalse( str_contains( $js, "=== 'undefined' ? {}" ) );
	assertFalse( str_contains( $js, 'buildTemplate' ) );
	assertFalse( str_contains( $js, "html +=" ) );
} );

test( '通用渲染器：缩略图组件不注入 CSS，裁剪预览按视口缩小', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );
	$start = strpos( $js, 'const WkrThumbnailCard' );
	$end = strpos( $js, 'const WkrInput' );
	$card = substr( $js, $start, $end - $start );

	assertFalse( str_contains( $card, 'injectStyles' ) );
	assertFalse( str_contains( $card, 'style.textContent' ) );
	assertFalse( str_contains( $card, '.wkr-thumbnail-img' ) );
	assertFalse( str_contains( $card, '.wkr-cropper-container' ) );
	assertTrue( str_contains( $card, 'createCropSource' ) );
	assertTrue( str_contains( $card, 'Math.min( 800, window.innerWidth * 0.85 )' ) );
	assertTrue( str_contains( $card, 'Math.min( 600, window.innerHeight * 0.55 )' ) );
	assertTrue( str_contains( $card, "objectFit: 'cover'" ) );
	assertTrue( str_contains( $card, 'is-flex is-align-items-center is-justify-content-center is-clickable' ) );
	assertTrue( str_contains( $card, 'max-height: 60vh' ) );
} );

test( '通用渲染器：单字段密码眼睛与 bulma 样式外壳', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );

	// 密码可见是每字段局部状态：字段类型判断、局部 revealed、按钮只切自己。
	assertTrue( str_contains( $js, "this.field.type === 'password'" ) );
	assertTrue( str_contains( $js, 'revealed: false' ) );
	// 眼睛用 span + bulma 原生工具类 is-clickable/has-text-grey，不用 button（免去边框/背景/padding 重置）。
	assertTrue( str_contains( $js, 'class="icon is-right is-clickable has-text-grey pw-toggle"' ) );
	assertFalse( str_contains( $js, 'class="icon is-right pw-toggle"' ) );
	assertTrue( str_contains( $js, "revealed = !revealed" ) );
	assertTrue( str_contains( $js, "declared.revealed" ) );
	assertFalse( str_contains( $js, 'password_toggle' ) );

	// bulma 样式外壳：尺寸、图标、addon、帮助文本。
	assertTrue( str_contains( $js, 'has-icons-left' ) );
	assertTrue( str_contains( $js, 'has-icons-right' ) );
	assertTrue( str_contains( $js, "'has-addons': hasAddons" ) );
	assertTrue( str_contains( $js, 'class="help"' ) );
	assertTrue( str_contains( $js, 'field.icon_left' ) );
	assertTrue( str_contains( $js, 'field.addon_left' ) );
	assertTrue( str_contains( $js, 'field.help_class' ) );
	// 水平字段的 help 必须位于内层 .field 内、控件下方，避免成为 .field-body 的 flex 子项被排到右侧。
	assertTrue( preg_match( '/field\.addon_right[^\n]*\n\s*<p v-if="field\.help"/', $js ) === 1 );
	assertTrue( str_contains( $js, 'labelWidth' ) );
} );

test( '通用渲染器：移动端隐藏 label，图像上传悬停显示提示', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );

	assertTrue( substr_count( $js, 'class="label is-hidden-mobile"' ) === 2 );
	assertTrue( str_contains( $js, "label: { type: String, default: '' }" ) );
	assertTrue( str_contains( $js, ':title="label"' ) );
	assertFalse( str_contains( $js, ':title="placeholder"' ) );
} );

test( '通用渲染器：原生可选属性不设默认值，避免空属性拦截提交', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );

	// pattern/min/max/step/maxlength 若默认 ''，Vue 会渲染成 pattern="" 等空属性，
	// 其中空 pattern 被浏览器当作校验约束，令 required 字段永远 invalid、submit 被拦截。
	foreach ( array( 'pattern', 'min', 'max', 'step', 'maxlength' ) as $attr ) {
		assertTrue( preg_match( '/\b' . $attr . ':\s*\{\s*type:\s*\[?\s*(String|Number)/', $js ) === 1, $attr );
		assertTrue( preg_match( '/\b' . $attr . ':\s*\{[^}]*default:/', $js ) === 0, $attr . ' 不能带 default' );
	}
	assertTrue( str_contains( $js, 'undefined 时 Vue 不渲染该属性' ) );
} );

test( '通用渲染器：每种字段类型都有注册项', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );
	$types = array(
		'text', 'number', 'email', 'password', 'url', 'color', 'date', 'range', 'tel',
		'textarea', 'select', 'radio', 'checkbox', 'hidden', 'html', 'step',
		'richtext', 'image_upload',
	);

	foreach ( $types as $type ) {
		assertTrue( preg_match( '/\b' . preg_quote( $type, '/' ) . '\s*:\s*\{\s*component:/', $js ) === 1, $type );
	}
} );

test( '通用模板：v-for 渲染字段，反馈在表单下方，样式内联', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );

	assertTrue( str_contains( $js, '<wkr-field v-for=' ) );
	assertTrue( str_contains( $js, ':field="field"' ) );
	assertTrue( strpos( $js, 'v-if="form.header_html"' ) < strpos( $js, '<wkr-field v-for=' ) );
	assertTrue( strpos( $js, 'type="submit"' ) < strpos( $js, 'v-if="form.footer_html"' ) );
	assertTrue( strpos( $js, '</form>' ) < strpos( $js, 'v-show="msg"' ) );
	// 居中只作用于底部提交按钮（bulma is-grouped-centered），表单本身不限宽居中。
	assertTrue( str_contains( $js, 'field is-grouped is-grouped-centered' ) );
	assertFalse( str_contains( $js, 'margin: 0 auto' ) );
	// label 宽度由结构下发，而非写死固定值。
	assertTrue( str_contains( $js, "'--wkr-label-width': labelWidth" ) );
	// 眼睛可点、必填星号一律用 bulma 原生工具类，不写自定义 CSS、不写死容器 id。
	assertTrue( str_contains( $js, 'is-clickable' ) );
	assertTrue( str_contains( $js, 'has-text-grey' ) );
	assertTrue( str_contains( $js, 'has-text-danger mr-1' ) );
	assertFalse( str_contains( $js, '#wkr-generic-form' ) );
	assertFalse( str_contains( $js, 'pointer-events: auto' ) );
	assertFalse( str_contains( $js, '.pw-toggle {' ) );
	// label 固定宽度通过字段自身内联样式消费 CSS 变量，不再注入全局样式表。
	assertTrue( str_contains( $js, "flex: '0 0 var(--wkr-label-width, 8rem)'" ) );
	assertTrue( str_contains( $js, "flex: '1 1 auto'" ) );
	assertTrue( str_contains( $js, 'style="margin-bottom: 0"' ) );
	assertFalse( str_contains( $js, 'document.head.appendChild' ) );
	// 表单模块不再需要 form.vue 空壳模板。
	assertFalse( is_file( dirname( __DIR__ ) . '/src/Api/ModuleVue/form.vue' ) );
} );

test( '按需加载：dashboard 不静态加载 form-builder.js，wkr.js 按 type=form 加载', function (): void {
	$html = (string) file_get_contents( dirname( __DIR__ ) . '/dashboard/index.php' );
	$js   = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );

	assertFalse( str_contains( $html, '/assets/form-builder.js' ) );
	// 薄入口：_wkr_render_form 未定义才动态拉 form-builder.js。
	assertTrue( str_contains( $js, 'async function wkr_render_form' ) );
	assertTrue( str_contains( $js, "typeof _wkr_render_form !== 'function'" ) );
	assertTrue( str_contains( $js, "wkr_load_script( '/assets/form-builder.js' )" ) );
	// wkr_ajax_embed 按 type 分发 form。
	assertTrue( str_contains( $js, "payload.type === 'form'" ) );
	assertTrue( str_contains( $js, 'await wkr_render_form( el, payload.structure' ) );
	// 渲染失败与 html 分支一致，必须过渡回自然高度，避免容器卡在请求前锁定的高度。
	assertTrue( preg_match( "/'Form render failed';/", $js ) === 1 );
	assertTrue( preg_match( "/catch \( error \) \{\s*wkr_inner_html\( el, '' \);\s*wkr_transition_height\( el, wkr_transition_time \);\s*wkr_embed_last_error = \( error && error.message \) \|\| 'Form render failed';/", $js ) === 1 );
} );

test( '项目全局数据对象 wkr 提供语言，两个表单渲染器直接复用', function (): void {
	$wkr  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );
	$form = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );
	$post = (string) file_get_contents( dirname( __DIR__ ) . '/assets/post-form.js' );

	// 语言由 wkr_head() 服务端下发，wkr.js 不再从 dashboard_data / module_data 自行推导。
	assertFalse( str_contains( $wkr, 'window.wkr = window.wkr || {}' ) );
	assertFalse( str_contains( $wkr, 'dashboard_data.locale === \'zh_CN\'' ) );
	assertFalse( str_contains( $wkr, 'module_data.lang === \'zh_CN\'' ) );
	assertFalse( str_contains( $wkr, 'function wkr_editor_language' ) );
	assertFalse( str_contains( $form, 'function wkr_form_editor_language' ) );
	assertFalse( str_contains( $form, 'function wkr_editor_language' ) );
	assertFalse( str_contains( $post, 'function wkr_editor_language' ) );
	assertTrue( str_contains( $form, 'language: wkr.lang' ) );
	assertTrue( str_contains( $post, 'language: wkr.lang' ) );
} );

test( '表单模块基类：type=form 且结构输出转交子类', function (): void {
	$file = dirname( __DIR__ ) . '/src/Api/ModuleApiForm.php';
	$php  = (string) file_get_contents( $file );

	assertTrue( str_contains( $php, "protected string \$type = 'form'" ) );
	assertTrue( str_contains( $php, 'abstract protected function buildFormStructure(): array' ) );
	assertTrue( str_contains( $php, '#[\\Override]' ) );
	assertTrue( is_file( $file ) );
} );

test( 'PHP 生成器字段方法与前端 FIELD_CONTROLS 注册表严格一致', function (): void {
	$php = (string) file_get_contents( dirname( __DIR__ ) . '/src/Form/FormBuilder.php' );
	$js  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );

	assertTrue( preg_match( '/const FIELD_CONTROLS = \{(.*?)\};/s', $js, $m ) === 1 );
	$registry = $m[1];

	$ref = new ReflectionClass( FormBuilder::class );
	$types = array();
	foreach ( $ref->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
		$name = $method->getName();
		if ( ! str_starts_with( $name, 'add' ) || in_array( $name, array( 'addAttr', 'addField' ), true ) ) {
			continue;
		}
		$type = strtolower( preg_replace( '/(?<!^)[A-Z]/', '_$0', substr( $name, 3 ) ) ?? '' );
		if ( $type === 'rich_text' ) {
			$type = 'richtext';
		}
		$types[] = $type;
		assertTrue( preg_match( '/\b' . preg_quote( $type, '/' ) . '\s*:\s*\{\s*component:/', $registry ) === 1, $type );
	}
	assertSame( 18, count( $types ) );
	foreach ( array( 'addTags', 'addDropdownSearch', 'addMultiLevelDropdown', 'addFileUpload', 'addPrice', 'addPaidContent' ) as $removed ) {
		assertFalse( str_contains( $php, 'function ' . $removed ) );
	}
	assertFalse( str_contains( $php, "'tags', 'multi_level_dropdown'" ) );
} );

test( '通用渲染器：富文本插图可关闭、autosave 按实例隔离、checkbox 组不设原生 required', function (): void {
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );

	assertTrue( str_contains( $js, 'allowImage: { type: Boolean, default: true }' ) );
	assertTrue( str_contains( $js, "( this.allowImage ? ' image wkrimage' : '' )" ) );
	assertTrue( str_contains( $js, "( this.allowImage ? 'wkrimage ' : '' )" ) );
	assertTrue( str_contains( $js, "'tinymce-autosave-' + ( this.post_id || this.editorId )" ) );
	assertTrue( str_contains( $js, "postId: form.post_id || 0" ) );
	assertTrue( str_contains( $js, ":required=\"choiceType === 'radio' ? required : false\"" ) );
	// 插件式遗留能力已移除，表单结构不再注入可执行脚本或前后置 HTML。
	assertFalse( str_contains( $js, 'form.before_html' ) );
	assertFalse( str_contains( $js, 'form.after_html' ) );
	assertFalse( str_contains( $js, 'wkr-form-script' ) );
	assertFalse( str_contains( $js, 'form.script' ) );
} );

test( 'wkrinit 上下文工具栏按 image 插件是否存在生成，关闭插图时不注册无效按钮', function (): void {
	$dir = dirname( __DIR__ ) . '/assets/lib/tinymce/plugins/wkrinit/';
	foreach ( array( 'plugin.js', 'plugin.min.js' ) as $file ) {
		$js = (string) file_get_contents( $dir . $file );
		assertTrue( str_contains( $js, "editor.options.get('plugins')" ) );
		assertTrue( str_contains( $js, "'alignleft aligncenter alignright' + (hasImage ? ' image' : '')" ) );
		assertFalse( str_contains( $js, "items: 'alignleft aligncenter alignright image'" ) );
	}
} );

test( 'wkrimage 上传失败展示后端详细错误，不再静默丢弃异常', function (): void {
	$dir = dirname( __DIR__ ) . '/assets/lib/tinymce/plugins/wkrimage/';
	foreach ( array( 'plugin.js', 'plugin.min.js' ) as $file ) {
		$js = (string) file_get_contents( $dir . $file );
		assertTrue( str_contains( $js, 'wkr_format_api_error(error)' ) );
		assertTrue( str_contains( $js, 'editor.windowManager.alert(text)' ) );
		assertFalse( str_contains( $js, 'notificationManager.open' ) );
		assertTrue( preg_match( '/onChange: async function[\s\S]*?try \{[\s\S]*?\} catch \(error\) \{\s*showError\(error\);/', $js ) === 1 );
		assertFalse( str_contains( $js, 'window.alert(' ) );
	}
} );
