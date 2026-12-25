/*
 * 通用表单渲染器：读 type=form 模块返回的结构 JSON，纯前端渲染（不经任何 .vue 模板）。
 *
 * 加载方式：wkr.js 的 wkr_render_form 薄入口按需加载本文件，加载后暴露全局 _wkr_render_form。
 * 本文件自包含全部字段控件——富文本与缩略图两个复杂组件在此独立实现，不依赖 post-form.js 的全局 const，
 * 因此 post-form.js 未加载、或 dashboard 改为按需加载时，本渲染器都能独立工作。
 *
 * 结构分层：
 * - FIELD_CONTROLS 注册表是唯一认识字段类型的地方，type → 控件定义；
 *   加一种字段 = 写一个控件 + 注册一行，WkrField 与渲染器主体都不用改。
 * - WkrField 只管字段外壳（label / required / horizontal / bulma 样式壳），
 *   不认识具体控件；控件用 v-bind 收 props，用 modelValue / update:modelValue 双向绑定值。
 * - _wkr_render_form 只管表单外壳（提交 / 反馈 / 高度同步 / 必填校验）。
 *
 * 外壳样式走 bulma 原生：size（is-small/medium/large）、icon（has-icons-left/right）、
 * addon（field.has-addons）、help（p.help）。密码字段各自带一个眼睛按钮切换明文，
 * 状态留在 WkrField 局部，不牵连其它字段。
 *
 * 底层能力（wkr_upload_attachment / wkr_action / wkr_load_script / wkr_load_style /
 * wkr_transition_height / wkr_mount_vue）来自 wkr.js 公共层；tinymce / cropper 由控件按需加载。
 */

// ********************************* 复杂组件共用状态
// 富文本编辑器 ID 与 post-form.js 共用 window.__wkrRichEditorSeq 全局单调序号，
// 避免两个模块在同一页面生成重复 ID 而互相命中（详见 post-form.js 同处注释）。

// ********************************* 富文本编辑器：tinymce 按需加载
const WkrRichEditor = {
	name: 'WkrRichEditor',
	props: {
		modelValue: { type: String, default: '' },
		post_id: { type: [Number, String], default: 0 },
		parent_node: { type: Object, default: null },
		allowImage: { type: Boolean, default: true },
	},
	emits: ['update:modelValue'],
	data() {
		return { editor: null, resizeObserver: null, editorId: 'wkr-rich-editor-' + ( window.__wkrRichEditorSeq = ( window.__wkrRichEditorSeq || 0 ) + 1 ) };
	},
	watch: {
		modelValue( newVal ) {
			if ( this.editor && this.editor.getContent() !== newVal ) {
				this.editor.setContent( newVal );
			}
		},
	},
	mounted() {
		this.initEditor();
	},
	beforeUnmount() {
		if ( this.resizeObserver ) {
			this.resizeObserver.disconnect();
			this.resizeObserver = null;
		}
		if ( this.editor ) {
			this.editor.destroy();
			this.editor = null;
		}
	},
	methods: {
		async initEditor() {
			if ( typeof tinymce === 'undefined' ) {
				await wkr_load_script( '/assets/lib/tinymce/tinymce.min.js' );
			}
			this.buildEditor();
		},
		buildEditor() {
			const selector = '#' + this.editorId;
			const container = document.querySelector( selector );
			const parentNode = this.parent_node || ( container ? container.parentNode : null );
			const resizeObserver = new ResizeObserver( () => {
				if ( parentNode ) {
					wkr_transition_height( parentNode, wkr_transition_time );
				}
			} );
			this.resizeObserver = resizeObserver;
			if ( container ) {
				resizeObserver.observe( container );
			}

			tinymce.init( {
				branding: false,
				selector: selector,
				menubar: false,
				width: '100%',
				language: wkr.lang,
				autosave_restore_when_empty: true,
				// 无 post_id 时按实例 ID 隔离 autosave key，避免多个用户表单共用一份草稿。
				autosave_prefix: 'tinymce-autosave-' + ( this.post_id || this.editorId ),
				autosave_ask_before_unload: false,
				relative_urls: false,
				remove_script_host: false,
				pagebreak_separator: '<!--more-->',
				pagebreak_split_block: true,
				plugins: 'advlist autolink autoresize autosave code codesample fullscreen link lists pagebreak wordcount wkrinit' +
					( this.allowImage ? ' image wkrimage' : '' ),
				toolbar: 'styles | alignleft aligncenter alignright bullist numlist | ' +
					'blockquote ' + ( this.allowImage ? 'wkrimage ' : '' ) + 'link codesample pagebreak | removeformat code fullscreen',
				wkr_config: {
					oss_direct_upload: true,
					post_parent: Number( this.post_id ) || 0,
					upload_url: '/api/action/attachment/upload',
				},
				setup: ( editor ) => {
					this.editor = editor;
					editor.on( 'change', () => {
						if ( parentNode ) {
							parentNode.style.removeProperty( 'height' );
						}
						this.$emit( 'update:modelValue', editor.getContent() );
					} );
					editor.on( 'keyup', () => {
						this.$emit( 'update:modelValue', editor.getContent() );
					} );
				},
				init_instance_callback: ( editor ) => {
					const editorFrame = parentNode ? parentNode.querySelector( '.tox-tinymce' ) : null;
					if ( editorFrame ) {
						resizeObserver.observe( editorFrame );
					}
				},
			} );
		},
	},
	template: `<textarea :id="editorId" class="is-hidden" v-model="modelValue"></textarea>`,
};

// ********************************* 缩略图：浏览器直传 OSS，尺寸/比例不符时裁剪
const WkrThumbnailCard = {
	name: 'WkrThumbnailCard',
	props: {
		imgWidth: { type: Number, default: 100 },
		imgHeight: { type: Number, default: 100 },
		cropWidth: { type: Number, default: 300 },
		cropHeight: { type: Number, default: 300 },
		label: { type: String, default: '' },
		metaKey: { type: String, default: '_thumbnail_id' },
		postParent: { type: Number, default: 0 },
		thumbnail: { type: String, default: '' },
	},
	data() {
		return { previewUrl: '', uploading: false, error: '', tempImageUrl: '', cropper: null, showCropModal: false };
	},
	computed: {
		thumbnailUrl() {
			return this.previewUrl || this.thumbnail;
		},
	},
	methods: {
		triggerFileInput() {
			this.$refs.fileInput.click();
		},
		handleFileChange( event ) {
			const file = event.target.files[0];
			event.target.value = '';
			if ( ! file || ! file.type.startsWith( 'image/' ) ) {
				this.error = 'Please choose an image file';
				return;
			}

			this.error = '';
			const reader = new FileReader();
			reader.onload = ( e ) => this.inspectImage( e.target.result, file );
			reader.readAsDataURL( file );
		},
		inspectImage( dataUrl, file ) {
			const image = new Image();
			image.onload = () => {
				const sameRatio = Math.abs( image.width / image.height - this.imgWidth / this.imgHeight ) < 0.01;
				const withinSize = image.width <= this.cropWidth && image.height <= this.cropHeight;
				if ( sameRatio && withinSize ) {
					this.uploadImage( file );
					return;
				}
				this.openCropper( this.createCropSource( image, dataUrl ) ).catch( ( error ) => {
					this.error = ( error && error.message ) || 'Failed to load cropper';
				} );
			};
			image.src = dataUrl;
		},
		createCropSource( image, dataUrl ) {
			if ( ! image.width || ! image.height ) {
				return dataUrl;
			}
			const maxWidth = Math.min( 800, window.innerWidth * 0.85 );
			const maxHeight = Math.min( 600, window.innerHeight * 0.55 );
			const scale = Math.min( 1, maxWidth / image.width, maxHeight / image.height );
			if ( scale === 1 ) {
				return dataUrl;
			}
			const canvas = document.createElement( 'canvas' );
			canvas.width = Math.round( image.width * scale );
			canvas.height = Math.round( image.height * scale );
			canvas.getContext( '2d' ).drawImage( image, 0, 0, canvas.width, canvas.height );
			return canvas.toDataURL( 'image/webp', 0.9 );
		},
		async openCropper( dataUrl ) {
			if ( typeof Cropper === 'undefined' ) {
				await wkr_load_script( '/assets/lib/cropper/cropper.min.js' );
				await wkr_load_style( '/assets/lib/cropper/cropper.min.css' );
			}
			this.tempImageUrl = dataUrl;
			this.showCropModal = true;
			this.$nextTick( () => {
				this.cropper = new Cropper( this.$refs.cropImage, {
					aspectRatio: this.imgWidth / this.imgHeight,
					viewMode: 1,
					autoCropArea: 1,
				} );
			} );
		},
		applyCrop() {
			if ( ! this.cropper ) {
				return;
			}
			const canvas = this.cropper.getCroppedCanvas( {
				width: this.cropWidth,
				height: this.cropHeight,
			} );
			canvas.toBlob( ( blob ) => {
				this.uploadImage( new File( [ blob ], 'oss_file.webp', { type: 'image/webp' } ), blob );
			}, 'image/webp' );
			this.closeCropper();
		},
		cancelCrop() {
			this.closeCropper();
		},
		closeCropper() {
			if ( this.cropper ) {
				this.cropper.destroy();
				this.cropper = null;
			}
			this.showCropModal = false;
		},
		async uploadImage( file, blob = null ) {
			this.uploading = true;
			try {
				const sign = await wkr_upload_attachment( file, {
					post_parent: this.postParent,
					meta_key: this.metaKey,
				} );
				this.previewUrl = blob ? URL.createObjectURL( blob ) : ( sign.signed_url || sign.url );
			} catch ( error ) {
				this.error = ( error && error.message ) || 'Upload failed';
			} finally {
				this.uploading = false;
			}
		},
	},
	template: `
<div class="wkr-thumbnail-card" style="width: 100%;">
  <div class="is-flex is-align-items-center is-justify-content-center is-clickable" :title="label" :style="{ width: imgWidth + 'px', height: imgHeight + 'px', border: '1px dashed #dbdbdb', borderRadius: '4px' }" @click="triggerFileInput">
    <img v-if="thumbnailUrl" :src="thumbnailUrl" class="is-clickable" :style="{ objectFit: 'cover', display: 'block' }" :width="imgWidth" :height="imgHeight" />
    <input type="file" ref="fileInput" accept="image/*" class="is-hidden" @change="handleFileChange" />
  </div>
  <p v-if="error" class="help is-danger">{{ error }}</p>
  <span v-show="uploading" class="is-loading"></span>
</div>
<div class="modal" :class="{ 'is-active': showCropModal }">
  <div class="modal-background" @click="cancelCrop"></div>
  <div class="modal-card" style="max-width: 90vw;">
    <section class="modal-card-body has-text-centered">
      <i>Double-click to crop</i>
      <div class="is-clickable" style="max-width: 100%; max-height: 60vh; overflow: hidden;" @dblclick="applyCrop">
        <img :src="tempImageUrl" ref="cropImage" />
      </div>
    </section>
  </div>
</div>`,
};

// ********************************* 原生输入控件：九种 type 共用一个组件
const WkrInput = {
	props: {
		modelValue: { default: '' },
		inputType: { type: String, default: 'text' },
		name: { type: String, default: '' },
		revealed: { type: Boolean, default: false },
		size: { type: String, default: '' },
		// 原生可选属性不设默认值：undefined 时 Vue 不渲染该属性，
		// 否则 pattern="" / min="" 等空属性会被浏览器当作校验约束，拦截表单提交。
		placeholder: { type: String },
		required: { type: Boolean, default: false },
		disabled: { type: Boolean, default: false },
		readonly: { type: Boolean, default: false },
		autofocus: { type: Boolean, default: false },
		multiple: { type: Boolean, default: false },
		maxlength: { type: [ String, Number ] },
		min: { type: [ String, Number ] },
		max: { type: [ String, Number ] },
		step: { type: [ String, Number ] },
		pattern: { type: String },
	},
	emits: ['update:modelValue'],
	computed: {
		actualType() {
			if ( this.inputType === 'password' && this.revealed ) {
				return 'text';
			}
			return this.inputType;
		},
	},
	template: `<input class="input" :class="size" :type="actualType" :name="name" :value="modelValue"
		:placeholder="placeholder" :required="required" :disabled="disabled" :readonly="readonly"
		:autofocus="autofocus" :multiple="multiple" :maxlength="maxlength" :min="min" :max="max"
		:step="step" :pattern="pattern" @input="$emit('update:modelValue', $event.target.value)">`,
};

// ********************************* 文本域
const WkrTextarea = {
	props: {
		modelValue: { default: '' },
		name: { type: String, default: '' },
		size: { type: String, default: '' },
		placeholder: { type: String },
		required: { type: Boolean, default: false },
		disabled: { type: Boolean, default: false },
		readonly: { type: Boolean, default: false },
		maxlength: { type: [ String, Number ] },
	},
	emits: ['update:modelValue'],
	template: `<textarea class="textarea" :class="size" :name="name" :value="modelValue" :placeholder="placeholder"
		:required="required" :disabled="disabled" :readonly="readonly" :maxlength="maxlength"
		@input="$emit('update:modelValue', $event.target.value)"></textarea>`,
};

// ********************************* 下拉选择：options 为 name => value 字典
const WkrSelect = {
	props: {
		modelValue: { default: '' },
		name: { type: String, default: '' },
		label: { type: String, default: '' },
		placeholder: { type: String, default: '' },
		options: { type: Object, default: () => ({}) },
		size: { type: String, default: '' },
		required: { type: Boolean, default: false },
		disabled: { type: Boolean, default: false },
	},
	emits: ['update:modelValue'],
	template: `<div class="select" :class="size"><select :name="name" :value="modelValue" :required="required" :disabled="disabled"
		@change="$emit('update:modelValue', $event.target.value)">
		<option disabled value="">- {{ placeholder || label }} -</option>
		<option v-for="(val, optionName) in options" :key="optionName" :value="val">{{ optionName }}</option>
		</select></div>`,
};

// ********************************* 单选与多选：choiceType 由注册表注入
const WkrChoice = {
	props: {
		modelValue: { default: '' },
		choiceType: { type: String, default: 'radio' },
		options: { type: Object, default: () => ({}) },
		name: { type: String, default: '' },
		required: { type: Boolean, default: false },
	},
	emits: ['update:modelValue'],
	methods: {
		isChecked( value ) {
			if ( this.choiceType === 'checkbox' ) {
				return Array.isArray( this.modelValue ) && this.modelValue.includes( value );
			}
			return this.modelValue === value;
		},
		onChange( value, event ) {
			if ( this.choiceType !== 'checkbox' ) {
				this.$emit( 'update:modelValue', value );
				return;
			}
			const values = Array.isArray( this.modelValue ) ? this.modelValue.slice() : [];
			const index = values.indexOf( value );
			if ( event.target.checked && index === -1 ) {
				values.push( value );
			}
			if ( ! event.target.checked && index !== -1 ) {
				values.splice( index, 1 );
			}
			this.$emit( 'update:modelValue', values );
		},
	},
	template: `<div><label v-for="(val, optionName) in options" :key="optionName" :class="choiceType">
		<input :type="choiceType" :name="name" :value="val" :checked="isChecked(val)"
			:required="choiceType === 'radio' ? required : false"
			@change="onChange(val, $event)"> {{ optionName }}
		</label></div>`,
};

// ********************************* 隐藏域
const WkrHidden = {
	props: {
		modelValue: { default: '' },
		name: { type: String, default: '' },
	},
	template: `<input type="hidden" :name="name" :value="modelValue">`,
};

// ********************************* 原样 HTML 与分步标题：只读 value
const WkrHtml = {
	props: { modelValue: { type: String, default: '' } },
	template: `<div v-html="modelValue"></div>`,
};

const WkrStep = {
	props: { modelValue: { type: String, default: '' } },
	template: `<h4 class="title is-5">{{ modelValue }}</h4>`,
};

// ********************************* 注册表：唯一认识字段类型的地方
// fixed 注入类型固定的控件属性；valueless 标记不参与 modelValue 双向绑定。
const FIELD_CONTROLS = {
	text: { component: WkrInput, fixed: { inputType: 'text' } },
	number: { component: WkrInput, fixed: { inputType: 'number' } },
	email: { component: WkrInput, fixed: { inputType: 'email' } },
	password: { component: WkrInput, fixed: { inputType: 'password' } },
	url: { component: WkrInput, fixed: { inputType: 'url' } },
	color: { component: WkrInput, fixed: { inputType: 'color' } },
	date: { component: WkrInput, fixed: { inputType: 'date' } },
	range: { component: WkrInput, fixed: { inputType: 'range' } },
	tel: { component: WkrInput, fixed: { inputType: 'tel' } },
	textarea: { component: WkrTextarea },
	select: { component: WkrSelect },
	radio: { component: WkrChoice, fixed: { choiceType: 'radio' } },
	checkbox: { component: WkrChoice, fixed: { choiceType: 'checkbox' } },
	hidden: { component: WkrHidden },
	html: { component: WkrHtml },
	step: { component: WkrStep },
	richtext: { component: WkrRichEditor },
	image_upload: { component: WkrThumbnailCard, valueless: true },
};

// ********************************* 字段外壳：label / required / horizontal / bulma 样式壳
const WkrField = {
	name: 'WkrField',
	props: {
		field: { type: Object, required: true },
		horizontal: { type: Boolean, default: true },
		formSize: { type: String, default: '' },
		context: { type: Object, required: true },
	},
	data() {
		return { revealed: false };
	},
	computed: {
		control() {
			return FIELD_CONTROLS[ this.field.type ] || null;
		},
		wrapped() {
			return this.horizontal && ! this.field.bare;
		},
		isPassword() {
			return this.field.type === 'password';
		},
		size() {
			return this.field.size || this.formSize;
		},
		hasAddons() {
			return ! ! ( this.field.addon_left || this.field.addon_right );
		},
		controlClasses() {
			const classes = [];
			if ( this.field.icon_left ) {
				classes.push( 'has-icons-left' );
			}
			if ( this.isPassword || this.field.icon_right ) {
				classes.push( 'has-icons-right' );
			}
			return classes;
		},
		controlBindings() {
			const declared = this.control.component.props || {};
			const bindings = Object.assign( {}, this.control.fixed, this.field.props );
			// 外壳字段与共享上下文只传给声明了它们的控件，避免落成无意义 DOM 属性。
			[ 'name', 'label', 'required', 'size' ].forEach( ( key ) => {
				if ( declared[ key ] ) {
					bindings[ key ] = key === 'size' ? this.size : this.field[ key ];
				}
			} );
			if ( declared.context ) {
				bindings.context = this.context;
			}
			if ( declared.revealed ) {
				bindings.revealed = this.revealed;
			}
			if ( declared.post_id && this.context.postId ) {
				bindings.post_id = this.context.postId;
			}
			if ( declared.parent_node ) {
				bindings.parent_node = this.context.parentNode;
			}
			if ( ! this.control.valueless && declared.modelValue ) {
				bindings.modelValue = this.field.value;
				bindings['onUpdate:modelValue'] = ( value ) => {
					this.field.value = value;
				};
			}
			return bindings;
		},
	},
	template: `<div class="field" :class="[ size, { 'is-horizontal': wrapped } ]">
		<div v-if="wrapped" class="field-label" :class="size" :style="{ flex: '0 0 var(--wkr-label-width, 8rem)' }">
			<label class="label is-hidden-mobile" :class="size" style="margin-bottom: 0"><span v-if="field.required" class="has-text-danger mr-1">*</span>{{ field.label }}</label>
		</div>
		<div :class="wrapped ? 'field-body' : ''" :style="wrapped ? { flex: '1 1 auto' } : {}">
			<div class="field" :class="{ 'has-addons': hasAddons }">
				<div v-if="field.addon_left" class="control" v-html="field.addon_left"></div>
				<div class="control" :class="controlClasses">
					<label v-if="!wrapped && !field.bare && field.label" class="label is-hidden-mobile" :class="size">
						<span v-if="field.required" class="has-text-danger mr-1">*</span>{{ field.label }}
					</label>
					<component v-if="control" :is="control.component" v-bind="controlBindings"></component>
					<span v-if="field.icon_left" class="icon is-left" :class="size"><i :class="field.icon_left"></i></span>
					<span v-if="isPassword" class="icon is-right is-clickable has-text-grey pw-toggle" :class="size"
						role="button" tabindex="0" @click="revealed = !revealed" @keydown.enter.prevent="revealed = !revealed" @keydown.space.prevent="revealed = !revealed">
						<i class="fa-solid" :class="revealed ? 'fa-eye-slash' : 'fa-eye'"></i>
					</span>
					<span v-if="field.icon_right && !isPassword" class="icon is-right" :class="size"><i :class="field.icon_right"></i></span>
				</div>
				<div v-if="field.addon_right" class="control" v-html="field.addon_right"></div>
				<p v-if="field.help" class="help" :class="field.help_class">{{ field.help }}</p>
			</div>
		</div>
	</div>`,
};

// 表单外壳模板：即原 form.vue 的 HTML 部分，去掉 <style>/<script> 后内联于此。
// 反馈区在 </form> 下方，按钮容器用 is-grouped-centered 居中（对齐 post form 交互）。
const WKR_FORM_TEMPLATE = `
<div class="wkr-form" :class="formClasses" :style="{ '--wkr-label-width': labelWidth }">
	<form v-bind="formAttrs" @submit.prevent="handleSubmit">
		<div v-if="form.header_html" v-html="form.header_html"></div>
		<wkr-field v-for="(field, index) in form.fields" :key="index"
			:field="field" :horizontal="isHorizontal" :form-size="form.size" :context="controlContext"></wkr-field>
		<div class="field is-grouped is-grouped-centered">
			<div class="control">
				<button type="submit" class="button" :class="[ 'is-' + wkr.color.primary, formClasses, form.submit.class, { 'is-loading': busy } ]">{{ form.submit.text }}</button>
			</div>
		</div>
	</form>
	<div v-show="msg" class="notification is-light is-small" :class="{ 'is-danger': hasError }">{{ msg }}</div>
	<div v-if="form.footer_html" class="has-text-centered mt-3" v-html="form.footer_html"></div>
</div>`;

// 挂载前规范化结构：props 必须是对象；数组 value 由生成端给对形状。
function wkr_normalize_form( formJson ) {
	const form = JSON.parse( JSON.stringify( formJson ) );
	form.fields = ( form.fields || [] ).map( function ( field ) {
		if ( ! field.props || typeof field.props !== 'object' || Array.isArray( field.props ) ) {
			field.props = {};
		}
		return field;
	} );
	return form;
}

// 真正的渲染入口：由 wkr.js 的 wkr_render_form 薄入口按需加载本文件后调用。
function _wkr_render_form( container, formJson ) {
	const el = typeof container === 'string' ? document.querySelector( container ) : container;
	if ( ! ( el instanceof Element ) || ! formJson ) {
		return null;
	}

	const form = wkr_normalize_form( formJson );
	// 高度过渡作用于承载容器本身：wkr_ajax_embed 请求前锁的就是 el，
	// 挂载后必须过渡同一个元素才能把锁定的旧高度过渡到新内容高度（用 parentNode 会作用在body，容器卡在旧高度）。
	const parent = el;
	const formAttrs = {};
	Object.keys( form.attrs || {} ).forEach( function ( key ) {
		if ( key !== 'is-horizontal' && form.attrs[ key ] ) {
			formAttrs[ key ] = form.attrs[ key ];
		}
	} );

	// 共享上下文：parentNode 供富文本高度同步，postId 供富文本插图归属与 autosave 前缀。
	const controlContext = { parentNode: parent, postId: form.post_id || 0 };
	const formClasses = form.size ? [ form.size ] : [];

	const options = {
		template: WKR_FORM_TEMPLATE,
		data() {
			return {
				form: form,
				formAttrs: formAttrs,
				formClasses: formClasses,
				labelWidth: form.label_width || '',
				controlContext: controlContext,
				isHorizontal: !! form.attrs[ 'is-horizontal' ],
				busy: false,
				msg: '',
				hasError: false,
			};
		},
		components: { WkrField },
		mounted() {
			wkr_transition_height( parent, wkr_transition_time );
		},
		updated() {
			this.$nextTick( function () {
				wkr_transition_height( parent, wkr_transition_time );
			} );
		},
		methods: {
			validateRequired() {
				return this.form.fields.every( function ( field ) {
					if ( ! field.required || ! field.name ) {
						return true;
					}
					const value = field.value;
					return ! ( value === '' || value === null || typeof value === 'undefined'
						|| ( Array.isArray( value ) && value.length === 0 ) );
				} );
			},
			collectValues() {
				const out = {};
				this.form.fields.forEach( function ( field ) {
					if ( field.name ) {
						out[ field.name ] = field.value;
					}
				} );
				return out;
			},
			clearMessage() {
				this.msg = '';
				this.hasError = false;
			},
			async handleSubmit() {
				if ( this.busy ) {
					return;
				}
				if ( ! this.validateRequired() ) {
					this.hasError = true;
					this.msg = this.form.required_message || 'Please fill in all required fields';
					return;
				}

				this.busy = true;
				this.clearMessage();
				try {
					const values = this.collectValues();
					const payload = this.form.payload_root ? { [ this.form.payload_root ]: values } : values;
					const result = await wkr_action( this.form.action, payload );
					this.msg = ( result && result.message ) || this.form.saved_message || 'Saved';
					this.hasError = false;
					window.dispatchEvent( new CustomEvent( 'wkr:form-saved', { detail: { form_id: this.form.attrs.id } } ) );
				} catch ( e ) {
					this.hasError = true;
					this.msg = wkr_format_api_error( e );
				} finally {
					this.busy = false;
				}
			},
		},
	};

	return wkr_mount_vue( el, options );
}
