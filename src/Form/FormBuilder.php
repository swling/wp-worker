<?php
declare( strict_types=1 );

namespace App\Form;

/**
 * 表单结构生成器：把字段声明导出为 JSON 结构交前端渲染。
 *
 * 本类只产出结构数组（getStructure），不在 PHP 侧渲染 HTML——本项目模板不跑 PHP。
 * 每个字段自描述：外壳字段（type/name/label/value/required/bare 及 bulma 样式属性）由通用渲染器消费，
 * props 是控件自己的参数，键名与前端组件的 props 一致（驼峰），渲染器原样 v-bind。
 * 生成器不维护 data 袋子，也不认识具体控件的参数含义，只按字段类型补齐通用契约。
 *
 * 字段类型仅限 assets/form-builder.js 的 FIELD_CONTROLS 已注册项；前端不支持的类型不要在此添加方法。
 * 支持 payload 分区（setPayloadRoot）：现有 action 期望 { user: { ... } }，
 * 渲染器按 root 把字段值分组后再提交，业务 action 无需改动。
 */
final class FormBuilder {
	/** @var array<string, mixed> 表单级属性 */
	private array $attrs = array();

	/** @var string 控件尺寸：is-normal/is-small/is-medium/is-large */
	private string $size = 'is-normal';

	/** @var string 水平表单 label 宽度 */
	private string $labelWidth = '8rem';

	/** @var int 富文本所属文章 ID，0 表示无归属 */
	private int $postId = 0;

	/** @var string 提交接口短路径 */
	private string $action = '';

	/** @var string payload 分区键名，空表示扁平提交 */
	private string $payloadRoot = '';

	/** @var string 提交按钮文案 */
	private string $submitText = '';

	/** @var string 提交按钮附加 class */
	private string $submitClass = '';

	/** @var string 保存成功提示 */
	private string $savedMessage = '';

	/** @var string 必填校验失败提示 */
	private string $requiredMessage = '';

	/** @var string 所有字段之前的页头 HTML */
	private string $headerHtml = '';

	/** @var string 提交按钮之后的页脚 HTML */
	private string $footerHtml = '';

	/** @var array<int, array<string, mixed>> 字段声明 */
	private array $fields = array();

	/** @var array<string, mixed> 外壳字段默认值 */
	private const SHELL_DEFAULTS = array(
		'name'        => '',
		'label'       => '',
		'value'       => '',
		'required'    => false,
		'size'        => '',
		'help'        => '',
		'help_class'  => '',
		'icon_left'   => '',
		'icon_right'  => '',
		'addon_left'  => '',
		'addon_right' => '',
	);

	/**
	 * 值固定为数组的字段类型：在生成端就给对形状，渲染器不必按类型改写数据。
	 * @var array<int, string>
	 */
	private const ARRAY_TYPES = array( 'checkbox' );

	/**
	 * 不渲染 label 外壳的字段类型。
	 * @var array<int, string>
	 */
	private const BARE_TYPES = array( 'html', 'hidden', 'step' );

	/**
	 * 真正有 placeholder 入口的字段类型：文本类输入、textarea、select 的禁用提示项；
	 * 未声明时用 label 兜底，必填再加 * 前缀。color/date/range 等浏览器不显示 placeholder，故不列入。
	 * @var array<int, string>
	 */
	private const PLACEHOLDER_TYPES = array(
		'text', 'number', 'email', 'password', 'url', 'tel', 'textarea', 'select',
	);

	/**
	 * 构造：生成表单 id 并写入属性。
	 * @param string $id 表单 id，空则自动生成
	 */
	public function __construct( string $id = '' ) {
		$formId = $id === '' ? 'wkr-form-' . uniqid() : $id;
		$this->addAttr( 'id', $formId );
		$this->addAttr( 'is-horizontal', true );
	}

	/**
	 * 追加表单属性。
	 * @param string $key 属性名
	 * @param mixed $value 属性值
	 * @return static 当前实例
	 */
	public function addAttr( string $key, mixed $value ): static {
		$this->attrs[ $key ] = $value;

		return $this;
	}

	/**
	 * 设置非水平表单。
	 * @return static 当前实例
	 */
	public function setVertical(): static {
		$this->attrs['is-horizontal'] = false;

		return $this;
	}

	/**
	 * 设置全局控件尺寸。
	 * @param string $size is-normal/is-small/is-medium/is-large
	 * @return static 当前实例
	 */
	public function setSize( string $size ): static {
		$this->size = $size;

		return $this;
	}

	/**
	 * 设置水平表单 label 宽度。
	 * @param string $width CSS 宽度值
	 * @return static 当前实例
	 */
	public function setLabelWidth( string $width ): static {
		$this->labelWidth = $width;

		return $this;
	}

	/**
	 * 设置富文本所属文章 ID，供插图上传与 autosave 前缀使用。
	 * @param int $postId 文章 ID，0 表示无归属
	 * @return static 当前实例
	 */
	public function setPostId( int $postId ): static {
		$this->postId = $postId;

		return $this;
	}

	/**
	 * 设置提交接口（动作类仅支持 POST）。
	 * @param string $action 接口短路径（如 user/update-profile）
	 * @return static 当前实例
	 */
	public function setAction( string $action ): static {
		$this->action = $action;

		return $this;
	}

	/**
	 * 设置 payload 分区键名：字段值包进该键下再提交。
	 * @param string $root 分区键名，空表示扁平提交
	 * @return static 当前实例
	 */
	public function setPayloadRoot( string $root ): static {
		$this->payloadRoot = $root;

		return $this;
	}

	/**
	 * 设置提交按钮。
	 * @param string $text 按钮文案
	 * @param string $class 附加 class
	 * @return static 当前实例
	 */
	public function setSubmit( string $text, string $class = '' ): static {
		$this->submitText  = $text;
		$this->submitClass = $class;

		return $this;
	}

	/**
	 * 设置保存成功与必填失败提示。
	 * @param string $saved 保存成功提示
	 * @param string $required 必填失败提示
	 * @return static 当前实例
	 */
	public function setSavedMessage( string $saved, string $required = '' ): static {
		$this->savedMessage   = $saved;
		$this->requiredMessage = $required;

		return $this;
	}

	/**
	 * 单独设置必填失败提示。
	 * @param string $message 提示文案
	 * @return static 当前实例
	 */
	public function setRequiredMessage( string $message ): static {
		$this->requiredMessage = $message;

		return $this;
	}

	/**
	 * 设置所有字段之前的页头 HTML：仅用于说明或辅助展示，不参与字段收集与必填校验。
	 * @param string $html HTML 片段
	 * @return void
	 */
	public function setHeaderHtml( string $html ): void {
		$this->headerHtml = $html;
	}

	/**
	 * 设置提交按钮之后的页脚 HTML：仅用于次要辅助入口，不参与字段收集与必填校验。
	 * @param string $html HTML 片段
	 * @return void
	 */
	public function setFooterHtml( string $html ): void {
		$this->footerHtml = $html;
	}

	/**
	 * 追加任意字段：调用方指定 type，props 原样下发给控件。
	 *
	 * 外壳字段只取 name/label/value/required，其余声明放进 props。
	 * 生成器只做两件类型相关的事：数组 value 给对初始形状、裸字段标记不渲染 label；
	 * inputType / required 等控件通用属性由渲染器注册表统一注入，本类不翻译控件参数。
	 *
	 * @param array<string, mixed> $args 字段声明，props 为控件参数数组
	 * @return void
	 */
	public function addField( array $args ): void {
		$type = (string) ( $args['type'] ?? '' );
		if ( $type === '' ) {
			return;
		}

		$field = array_merge( static::SHELL_DEFAULTS, array_intersect_key( $args, static::SHELL_DEFAULTS ) );
		$field['type'] = $type;
		$field['bare'] = in_array( $type, static::BARE_TYPES, true );

		if ( in_array( $type, static::ARRAY_TYPES, true ) && ! is_array( $field['value'] ) ) {
			$field['value'] = array();
		}

		$field['props'] = isset( $args['props'] ) && is_array( $args['props'] ) ? $args['props'] : array();
		if ( in_array( $type, static::PLACEHOLDER_TYPES, true ) && $field['label'] !== '' && ! array_key_exists( 'placeholder', $field['props'] ) ) {
			$field['props']['placeholder'] = $field['label'];
		}
		if ( $field['required'] && ! empty( $field['props']['placeholder'] ) && ! str_starts_with( (string) $field['props']['placeholder'], '*' ) ) {
			$field['props']['placeholder'] = '* ' . $field['props']['placeholder'];
		}
		$this->fields[] = $field;
	}

	/**
	 * 追加基础输入字段。
	 * @param string $type 字段类型
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	private function addInput( string $type, array $args ): void {
		$args['type'] = $type;
		$this->addField( $args );
	}

	/**
	 * 追加 text 字段。
	 * props 可用：inputType/placeholder/maxlength/min/max/step/pattern/disabled/readonly
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addText( array $args ): void {
		$this->addInput( 'text', $args );
	}

	/**
	 * 追加 number 字段。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addNumber( array $args ): void {
		$this->addInput( 'number', $args );
	}

	/**
	 * 追加 email 字段。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addEmail( array $args ): void {
		$this->addInput( 'email', $args );
	}

	/**
	 * 追加 password 字段。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addPassword( array $args ): void {
		$this->addInput( 'password', $args );
	}

	/**
	 * 追加 url 字段。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addUrl( array $args ): void {
		$this->addInput( 'url', $args );
	}

	/**
	 * 追加 color 字段。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addColor( array $args ): void {
		$this->addInput( 'color', $args );
	}

	/**
	 * 追加 date 字段。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addDate( array $args ): void {
		$this->addInput( 'date', $args );
	}

	/**
	 * 追加 range 字段。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addRange( array $args ): void {
		$this->addInput( 'range', $args );
	}

	/**
	 * 追加 tel 字段。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addTel( array $args ): void {
		$this->addInput( 'tel', $args );
	}

	/**
	 * 追加 textarea 字段。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addTextarea( array $args ): void {
		$this->addInput( 'textarea', $args );
	}

	/**
	 * 追加 select 字段。props.options 为 name => value 字典。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addSelect( array $args ): void {
		$this->addInput( 'select', $args );
	}

	/**
	 * 追加 radio 字段。props.options 为 name => value 字典。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addRadio( array $args ): void {
		$this->addInput( 'radio', $args );
	}

	/**
	 * 追加 checkbox 字段。props.options 为 name => value 字典，value 固定数组。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addCheckbox( array $args ): void {
		$this->addInput( 'checkbox', $args );
	}

	/**
	 * 追加 hidden 字段。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addHidden( array $args ): void {
		$this->addInput( 'hidden', $args );
	}

	/**
	 * 追加富文本字段（WkrRichEditor 组件）。
	 * props 可用：allowImage（默认 true，false 时不加载插图插件与按钮）；
	 * post_id / parent_node 由渲染器上下文注入。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addRichText( array $args ): void {
		$this->addInput( 'richtext', $args );
	}

	/**
	 * 追加单图上传字段（WkrThumbnailCard 组件，签名时自动归属当前用户）。
	 * props 可用：imgWidth/imgHeight/cropWidth/cropHeight/metaKey/postParent/thumbnail。
	 * @param array<string, mixed> $args 字段声明
	 * @return void
	 */
	public function addImageUpload( array $args ): void {
		$this->addInput( 'image_upload', $args );
	}

	/**
	 * 追加原样 HTML 字段。
	 * @param string $html HTML 片段
	 * @return void
	 */
	public function addHtml( string $html ): void {
		$this->addField( array( 'type' => 'html', 'value' => $html ) );
	}

	/**
	 * 追加分步标识。
	 * @param string $text 步骤文案
	 * @return void
	 */
	public function addStep( string $text = '' ): void {
		$this->addField( array( 'type' => 'step', 'value' => $text ) );
	}

	/**
	 * 导出表单结构数组，交前端渲染。
	 * @return array<string, mixed>
	 */
	public function getStructure(): array {
		return array(
			'attrs'            => $this->attrs,
			'size'             => $this->size,
			'label_width'      => $this->labelWidth,
			'post_id'          => $this->postId,
			'fields'           => $this->fields,
			'submit'           => array( 'text' => $this->submitText, 'class' => $this->submitClass ),
			'action'           => $this->action,
			'payload_root'     => $this->payloadRoot,
			'saved_message'    => $this->savedMessage,
			'required_message' => $this->requiredMessage,
			'header_html'      => $this->headerHtml,
			'footer_html'      => $this->footerHtml,
		);
	}
}
