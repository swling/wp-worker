/**
 * Post 表单组件层：照搬插件 static/js/form-vue.js 的组件与 PostFormComponent，
 * 只做本项目 HTTP 栈的最小适配（引入 wkr.js/filter.js 的全局函数，前缀 wnd_ → wkr_）。
 *
 * 依赖顺序：wkr.js → filter.js → 本文件 → 模块 .vue 的内联 <script>。
 * 本文件只提供组件层，不注册任何页面入口，由使用方按需引入。
 * 这里定义的是顶层全局类/组件，供 .vue 内联脚本直接 extends / 注册，与插件同形。
 *
 * 与插件的关键差异：
 * - 数据接口改为 wkr_query('post/edit')，返回的是已拆壳的数据对象（无 res.status 层）；
 * - 提交改为结构化分区 { post, meta, wnd_meta, term }，不再用 _post_ / _wpmeta_ / _meta_ / _term_ 前缀；
 * - term 的键直接用项目 Schema 声明的 taxonomy 名；层级分类法提交 term_taxonomy_id，
 *   非层级分类法提交 slug（对齐插件原版），与后端按 hierarchical 分流的值格式契约一致。
 *
 * 文件上传：thumbnail-card / file-uploader 调用 wkr_upload_attachment，先从
 * /api/action/attachment/sign-upload 取统一票据，再由浏览器按 PUT 直传 OSS；
 * 附件 ID 由服务端写入 wnd_attachments 与文章 meta，前端不感知存储后端。
 *
 * TODO（尚未移植的能力，留空但不发无效请求）：
 * - 付费附件：SKU 弹窗未落地。
 */

// ********************************* 富文本编辑器
// 每次挂载分配独立 ID：模块切换时旧实例的 DOM 先被替换、Vue 卸载晚一拍，
// 固定 ID 会让新编辑器在 TinyMCE 注册表里撞上尚未销毁的旧实例而初始化失败。
// 两个模块各自实现富文本编辑器，却共用 'wkr-rich-editor-' 前缀。若各用本地自增序号，两模块的 ID
// 都从 1 开始、必然重复，在同一个 document 里互相命中（querySelector 抓错节点、TinyMCE 按 id 的
// 注册表串号、beforeUnmount 的 destroy 误伤对方）→ 切换模块后一侧不渲染并抛 parentNode null。
// 故 post-form.js 与 form-builder.js 共用挂在 window 上的同一个全局单调序号，杜绝跨模块撞号。

const RichEditor = {
	name: 'RichEditor',
	props: {
		modelValue: { type: String, default: '' },
		post_id: { type: [Number, String], default: 0 },
		parent_node: { type: Object, default: null },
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
				autosave_prefix: 'tinymce-autosave-' + this.post_id,
				autosave_ask_before_unload: false,
				relative_urls: false,
				remove_script_host: false,
				pagebreak_separator: '<!--more-->',
				pagebreak_split_block: true,
				plugins: 'advlist autolink autoresize autosave code codesample fullscreen image link lists pagebreak wordcount wkrimage wkrinit',
				// 静态插件没有 wndpaidcontent，本项目的付费内容是独立表单字段，故不放入工具栏。
				toolbar: 'styles | alignleft aligncenter alignright bullist numlist | ' +
					'blockquote wkrimage link codesample pagebreak | removeformat code fullscreen',
				wkr_config: {
					oss_direct_upload: true,
					post_parent: Number( this.post_id ) || 0,
					// 本地上传预留：后端端点尚未实现，oss_direct_upload 切 false 时才会用到。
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

// ********************************* 可搜索下拉
const DropdownSearch = {
	name: 'DropdownSearch',
	props: {
		options: { type: Array, required: true },
		modelValue: { type: [String, Number], default: null },
		required: { type: Boolean, default: false },
		placeholder: { type: String, default: '...' },
	},
	emits: ['update:modelValue', 'select'],
	data() {
		return { search: '', isOpen: false, activeIndex: -1, selectedOption: null };
	},
	computed: {
		filteredOptions() {
			return this.options.filter( opt => String( opt.name ).toLowerCase().startsWith( this.search.toLowerCase() ) );
		},
		maybe_required() {
			return this.required ? ( this.options.length > 0 ) : false;
		},
	},
	mounted() {
		this.injectStyles();
		this.updateSelection();
	},
	watch: {
		modelValue: { immediate: true, handler() { this.updateSelection(); } },
		options: { immediate: true, handler() { this.updateSelection(); } },
	},
	methods: {
		updateSelection() {
			const match = this.modelValue == null ? null : this.options.find( opt => opt.value === this.modelValue );
			this.selectedOption = match || null;
			this.search = match ? match.name : '';
		},
		selectOption( opt ) {
			this.search = opt.name;
			this.selectedOption = opt;
			this.isOpen = false;
			this.$emit( 'select', opt );
			this.$emit( 'update:modelValue', opt.value );
		},
		handleKeydown( e ) {
			const filtered = this.filteredOptions;
			if ( ! this.isOpen && ( e.key === 'ArrowDown' || e.key === 'ArrowUp' ) ) {
				this.isOpen = true;
				return;
			}
			if ( e.key === 'ArrowDown' ) {
				this.activeIndex = ( this.activeIndex + 1 ) % filtered.length;
			} else if ( e.key === 'ArrowUp' ) {
				this.activeIndex = ( this.activeIndex - 1 + filtered.length ) % filtered.length;
			} else if ( e.key === 'Enter' ) {
				e.preventDefault();
				if ( this.activeIndex >= 0 && this.activeIndex < filtered.length ) {
					this.selectOption( filtered[ this.activeIndex ] );
				}
			}
		},
		handleBlur() {
			this.$nextTick( () => {
				this.search = this.selectedOption ? this.selectedOption.name : '';
				this.isOpen = false;
			} );
		},
		handleClickOnInput() {
			this.isOpen = true;
			if ( this.selectedOption ) {
				this.search = '';
			}
			this.$nextTick( () => this.$refs.input.focus() );
		},
		injectStyles() {
			const style = document.createElement( 'style' );
			style.textContent = `
.dropdown-search .is-active-option {
    cursor: pointer;
    background-color: #F0F0F0;
    transition: background-color 0.05s;
}`;
			document.head.appendChild( style );
		},
	},
	template: `
<div class="dropdown dropdown-search is-active column is-paddingless">
  <div class="dropdown-trigger" style="width: 100%;">
    <input ref="input" :class="[{'selected': selectedOption}, 'input']" type="text" :placeholder="placeholder"
      v-model="search" :disabled="options.length < 1" @mousedown="handleClickOnInput" @input="isOpen = true"
      @keydown="handleKeydown" @blur="handleBlur" :required="maybe_required" />
  </div>
  <div class="dropdown-menu" v-show="isOpen" style="width: 100%;">
    <div class="dropdown-content" style="overflow-y:auto;max-height:300px;z-index:99">
      <a v-for="(opt, index) in filteredOptions" :key="opt.value" class="dropdown-item"
        :class="[{'is-active-option': index === activeIndex}, {'is-selected-option': modelValue === opt.value}]"
        @mousedown.prevent="selectOption(opt)">{{ opt.name }}</a>
    </div>
  </div>
</div>`,
};

// ********************************* 多级联动下拉
const MultiLevelDropdown = {
	name: 'MultiLevelDropdown',
	components: { DropdownSearch },
	props: {
		options: { type: Array, default: () => [] },
		modelValue: { type: Array, default: () => [] },
		required: { type: Boolean, default: false },
	},
	emits: ['update:modelValue'],
	data() {
		return { selectedValues: [...this.modelValue], currentOptionsList: [] };
	},
	watch: {
		modelValue: {
			immediate: true,
			handler( val ) {
				if ( Array.isArray( val ) && JSON.stringify( val ) !== JSON.stringify( this.selectedValues ) ) {
					this.initializeFromModelValue( val );
				}
			},
		},
	},
	mounted() {
		this.initializeFromModelValue( this.modelValue );
	},
	methods: {
		initializeFromModelValue( val ) {
			this.selectedValues = [];
			this.currentOptionsList = [];
			let opts = this.options;
			for ( const value of val ) {
				this.currentOptionsList.push( opts );
				const selected = opts.find( opt => opt.value === value );
				if ( selected ) {
					this.selectedValues.push( selected.value );
					opts = selected.children || [];
				} else {
					break;
				}
			}
			if ( opts.length ) {
				this.currentOptionsList.push( opts );
			}
		},
		handleSelect( level, option ) {
			this.selectedValues.splice( level );
			this.selectedValues[ level ] = option.value;
			this.currentOptionsList.splice( level + 1 );
			if ( option.children && option.children.length ) {
				this.currentOptionsList.push( option.children );
			}
			this.$emit( 'update:modelValue', [...this.selectedValues] );
		},
	},
	template: `
<div class="dropdown-container columns is-gapless" style="width:100%">
  <dropdown-search v-for="(opts, index) in currentOptionsList" :key="index" :options="opts"
    :model-value="selectedValues[index] ?? null" :required="required"
    @update:modelValue="val => selectedValues[index] = val" @select="opt => handleSelect(index, opt)" />
</div>`,
};

// ********************************* 标签输入
const TagsInput = {
	name: 'TagsInput',
	props: {
		options: { type: Array, default: () => [] },
		maxTags: { type: Number, default: Infinity },
		modelValue: { type: Array, default: () => [] },
		required: { type: Boolean, default: false },
	},
	emits: ['update:modelValue'],
	data() {
		return { input: '', selectedIndex: -1, selectedTags: [], filteredOptions: [], pendingDeleteIndex: null };
	},
	mounted() {
		this.selectedTags = this.mapModelValueToTags( this.modelValue );
		this.filterOptions();
		this.injectStyles();
	},
	watch: {
		input() {
			this.filterOptions();
			this.pendingDeleteIndex = null;
		},
		modelValue( newVal ) {
			this.selectedTags = this.mapModelValueToTags( newVal );
			this.filterOptions();
		},
	},
	methods: {
		mapModelValueToTags( modelValue ) {
			return modelValue.map( val => {
				const found = this.options.find( opt => opt.value === val );
				return found || { name: val, value: val };
			} );
		},
		filterOptions() {
			const term = this.input.toLowerCase();
			const selectedValues = this.selectedTags.map( tag => tag.value );
			this.filteredOptions = this.options.filter(
				opt => String( opt.name ).toLowerCase().startsWith( term ) && ! selectedValues.includes( opt.value )
			);
			this.selectedIndex = -1;
		},
		addTag( tag ) {
			if ( this.selectedTags.length >= this.maxTags || this.selectedTags.some( t => t.value === tag.value ) ) {
				return;
			}
			this.selectedTags.push( tag );
			this.input = '';
			this.pendingDeleteIndex = null;
			this.$emit( 'update:modelValue', this.selectedTags.map( t => t.value ) );
		},
		addFromInput() {
			const term = this.input.trim();
			if ( ! term ) {
				return;
			}
			// 命中已有项用其 slug，新名称直接提交输入文本；后端按 WP term_exists 语义先 slug 后名称复用或新建。
			const existing = this.options.find( opt => String( opt.name ).toLowerCase() === term.toLowerCase() );
			this.addTag( existing || { name: term, value: term } );
		},
		removeTag( index ) {
			if ( index < 0 ) {
				return;
			}
			this.selectedTags.splice( index, 1 );
			this.pendingDeleteIndex = null;
			this.$emit( 'update:modelValue', this.selectedTags.map( t => t.value ) );
		},
		handleKeydown( e ) {
			const len = this.filteredOptions.length;
			if ( e.key === 'ArrowDown' && len > 0 ) {
				this.selectedIndex = ( this.selectedIndex + 1 ) % len;
			} else if ( e.key === 'ArrowUp' && len > 0 ) {
				this.selectedIndex = ( this.selectedIndex - 1 + len ) % len;
			} else if ( e.key === 'Enter' ) {
				e.preventDefault();
				if ( ! this.input.trim() ) {
					return;
				}
				const tag = this.filteredOptions[ this.selectedIndex ];
				if ( tag ) {
					this.addTag( tag );
				} else {
					this.addFromInput();
				}
			} else if ( e.key === 'Backspace' && this.input === '' ) {
				if ( this.pendingDeleteIndex === this.selectedTags.length - 1 ) {
					this.removeTag( this.pendingDeleteIndex );
				} else if ( this.selectedTags.length > 0 ) {
					this.pendingDeleteIndex = this.selectedTags.length - 1;
				}
			}
		},
		onFocus() {
			this.filterOptions();
		},
		handleBlur() {
			this.filteredOptions = [];
			this.selectedIndex = -1;
			this.pendingDeleteIndex = null;
		},
		isPendingDelete( index ) {
			return index === this.pendingDeleteIndex;
		},
		injectStyles() {
			const style = document.createElement( 'style' );
			style.textContent = `
.tags-input {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5em;
  border-bottom: 1px solid #dbdbdb;
  padding: 0.5em 0 0 0;
  min-height: 2.5em;
}
.tags-input input.input {
  border: none;
  box-shadow: none;
  flex: 1;
  min-width: 120px;
  padding: 0.25em 0.5em;
}
.tags-input input.input:focus {
  outline: none;
  box-shadow: none;
}
.tags-input .tag {
  margin-bottom: 0;
  display: flex;
  align-items: center;
}
.tags-input-warp .dropdown-item:hover, .tags-input-warp .dropdown-item.is-active {
  cursor: pointer;
  transition: background-color 0.05s;
  background-color: #f0f0f0;
}
      `;
			document.head.appendChild( style );
		},
	},
	template: `
<div class="tags-input-warp field dropdown is-active" style="width:100%">
  <div class="control tags-input" style="width:100%">
    <span v-for="(tag, index) in selectedTags" :key="tag.value" class="tag"
      :class="['is-medium', isPendingDelete(index) ? 'is-danger' : 'is-danger is-light']">
      {{ tag.name }}
      <a class="delete is-small" @click="removeTag(index)"></a>
    </span>
    <input class="input" type="text" v-model="input" @keydown="handleKeydown"
      :placeholder="selectedTags.length >= maxTags ? 'Maximum reached' : 'Add a tag...'"
      :disabled="selectedTags.length >= maxTags" @focus="onFocus" @blur="handleBlur" :required="required" />
  </div>
  <div v-show="filteredOptions.length && input && selectedTags.length < maxTags" class="dropdown-menu" style="width: 100%;">
    <ul class="dropdown-content is-marginless">
      <li v-for="(option, index) in filteredOptions" :key="option.value"
        :class="['dropdown-item', {'is-active': index === selectedIndex}]" @mousedown.prevent="addTag(option)">
        {{ option.name }}
      </li>
    </ul>
  </div>
</div>`,
};

// ********************************* 缩略图：浏览器直传 OSS，尺寸/比例不符时裁剪
const ThumbnailCard = {
	name: 'ThumbnailCard',
	props: {
		imgWidth: { type: Number, default: 100 },
		imgHeight: { type: Number, default: 100 },
		cropWidth: { type: Number, default: 300 },
		cropHeight: { type: Number, default: 300 },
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
		// 与原图展示尺寸同比且不超过裁剪输出尺寸时直接上传，否则进入裁剪。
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
				// 裁剪后的 blob 立即可预览，避免等 OSS 链接生效；预览状态只留在组件内部。
				this.previewUrl = blob ? URL.createObjectURL( blob ) : ( sign.signed_url || sign.url );
			} catch ( error ) {
				this.error = ( error && error.message ) || 'Upload failed';
			} finally {
				this.uploading = false;
			}
		},
	},
	template: `
<div class="thumbnail-card" style="width: 100%;">
  <div class="is-flex is-align-items-center is-justify-content-center is-clickable" :style="{ width: imgWidth + 'px', height: imgHeight + 'px', border: '1px dashed #dbdbdb', borderRadius: '4px' }" @click="triggerFileInput">
    <img v-if="thumbnailUrl" :src="thumbnailUrl" class="is-clickable" :style="{ objectFit: 'cover', display: 'block' }" :width="imgWidth" :height="imgHeight" />
    <input type="file" ref="fileInput" accept="image/*" class="is-hidden" @change="handleFileChange" />
  </div>
</div>
<div class="modal" :class="{ 'is-active': showCropModal }">
  <div class="modal-background" @click="cancelCrop"></div>
  <div class="modal-card" style="max-width: 90vw;">
    <section class="modal-card-body has-text-centered">
      <i>双击裁剪 / Double-click to crop</i>
      <div class="is-clickable" style="max-width: 100%; max-height: 60vh; overflow: hidden;" @dblclick="applyCrop">
        <img :src="tempImageUrl" ref="cropImage" />
      </div>
    </section>
  </div>
</div>`,
};

// ********************************* 附件上传：浏览器直传 OSS
let fileUploaderSeq = 0;
const FileUploader = {
	name: 'FileUploader',
	props: {
		postParent: { type: Number, default: 0 },
		metaKey: { type: String, default: 'file' },
		fileId: { type: Number, default: 0 },
		fileUrl: { type: String, default: '' },
		isPrivate: { type: Boolean, default: false },
	},
	data() {
		fileUploaderSeq += 1;

		return { inputId: 'wkr-file-' + fileUploaderSeq, currentId: this.fileId, currentUrl: this.fileUrl, uploading: false, error: '' };
	},
	watch: {
		fileId( value ) { this.currentId = value; },
		fileUrl( value ) { this.currentUrl = value; },
	},
	methods: {
		async handleFileChange( event ) {
			const file = event.target.files[0];
			if ( ! file ) {
				return;
			}

			this.error = '';
			this.uploading = true;
			try {
				const sign = await wkr_upload_attachment( file, {
					post_parent: this.postParent,
					meta_key: this.metaKey,
					is_private: this.isPrivate,
				} );
				this.currentId = sign.id;
				this.currentUrl = sign.signed_url || sign.url;
			} catch ( error ) {
				this.error = ( error && error.message ) || 'Upload failed';
			} finally {
				this.uploading = false;
				event.target.value = '';
			}
		},
		async deleteFile() {
			if ( ! this.currentId ) {
				return;
			}

			this.error = '';
			try {
				await wkr_action( 'attachment/delete', {
					file_id: this.currentId,
					meta_key: this.metaKey,
					post_parent: this.postParent,
				} );
				this.currentId = 0;
				this.currentUrl = '';
			} catch ( error ) {
				this.error = ( error && error.message ) || 'Delete failed';
			}
		},
	},
	template: `
<div class="file has-name is-fullwidth is-normal">
  <div class="file-label" style="cursor: default;">
    <input type="file" :id="inputId" class="file file-input" @change="handleFileChange" />
    <label class="file-cta is-clickable" :for="inputId">
      <span class="file-icon"><i class="fa fa-upload"></i></span>
    </label>
    <span class="file-name">
      <a v-if="currentUrl" :href="currentUrl" target="_blank"><i class="fas fa-download"></i> ……</a>
      <span v-else>……</span>
      <span v-show="currentId" class="is-pulled-right">
        <a class="delete is-medium" @click="deleteFile()" title="Delete"></a>
      </span>
    </span>
  </div>
</div>`,
};

// ********************************* 价格字段（TODO：SKU 弹窗未移植）
const PostPriceInput = {
	props: {
		modelValue: { type: [Number, String], default: '' },
	},
	emits: ['update:modelValue'],
	template: `
<div class="field has-addons">
  <div class="control is-expanded has-icons-left">
    <input placeholder="price" min="0" step="0.01" type="number" class="input" :value="modelValue"
      @input="$emit('update:modelValue', $event.target.value)" />
    <span class="icon is-left"><i class="fas fa-dollar-sign"></i></span>
  </div>
</div>`,
};

// ********************************* 付费内容
const PaidContent = {
	name: 'PaidContent',
	components: { PostPriceInput, FileUploader },
	props: {
		postParent: { type: Number, default: 0 },
		price: { type: [Number, String], default: 0 },
		fileId: { type: Number, default: 0 },
		fileUrl: { type: String, default: '' },
	},
	emits: ['update:price'],
	template: `
<div class="field is-horizontal">
  <div class="field-label is-normal"><label class="label is-hidden-mobile"><i class="fas fa-file-invoice-dollar"></i></label></div>
  <div class="field-body is-block">
    <div class="columns">
      <div class="column">
        <post-price-input :model-value="price" @update:modelValue="$emit('update:price', $event)" />
      </div>
      <div class="column upload-field">
        <file-uploader :post-parent="postParent" meta-key="file" :file-id="fileId" :file-url="fileUrl" is-private />
      </div>
    </div>
  </div>
</div>`,
};

// ********************************* 表单基类
class PostFormComponent extends VueClass {
	action = 'post/insert';

	// 挂载点的父节点，高度过渡需要。
	parent_node = null;

	// string 组件模板：留空则使用挂载点内部 DOM。
	template = ``;

	// 当前内容类型，由 module_data 下发。
	current_type = '';

	constructor( container ) {
		super( container );
		const containerNode = document.querySelector( container );
		this.parent_node = containerNode ? containerNode.parentNode : document.body;
		this.current_type = ( typeof module_data !== 'undefined' && module_data.post_type ) ? module_data.post_type : 'post';
	}

	data() {
		return {
			post: {},
			meta: {},
			terms: {},
			term_options: {},

			thumbnail: '',
			file_id: 0,
			file_url: '',

			parent_node: this.parent_node,
			action: this.action,
			current_type: this.current_type,
			i18n: ( typeof module_data !== 'undefined' && module_data.i18n ) ? module_data.i18n : {},

			loading: true,
			data_ready: false,
			submitting: false,
			submit_res: {},

			has_error: false,
			// link 是保存成功后的详情链接；revisionEditLink 是编辑被拦时后端回传的版本编辑链接。
			link: '',
			revisionEditLink: '',
			msg: '',
		};
	}

	mounted() {
		this.get_data();
		document.addEventListener( 'keydown', this.onKeydown );
		window.addEventListener( 'hashchange', this.get_data );
	}

	beforeUnmount() {
		document.removeEventListener( 'keydown', this.onKeydown );
		window.removeEventListener( 'hashchange', this.get_data );
	}

	components() {
		return {
			ThumbnailCard,
			RichEditor,
			DropdownSearch,
			MultiLevelDropdown,
			TagsInput,
			FileUploader,
			PostPriceInput,
			PaidContent,
		};
	}

	updated() {
		this.$nextTick( () => {
			wkr_transition_height( this.parent_node, wkr_transition_time );
		} );
	}

	handle_submit() {
		const form = this.$refs.formRef;
		if ( ! form ) {
			return;
		}
		let isValid = true;
		form.querySelectorAll( '[required]' ).forEach( field => {
			if ( ! field.value || ! String( field.value ).trim() ) {
				isValid = false;
			}
		} );
		if ( isValid ) {
			this.submit_data();
		}
	}

	onKeydown( event ) {
		const isCmdOrCtrl = event.metaKey || event.ctrlKey;
		if ( isCmdOrCtrl && event.key === 'Enter' ) {
			event.preventDefault();
			this.handle_submit();
			return;
		}
		if ( event.key === 'F8' ) {
			event.preventDefault();
			this.submit_res = {};
			this.link = '';
			this.revisionEditLink = '';
			this.msg = '';
			this.get_data();
		}
	}

	resizeTextarea( e ) {
		e.target.style['overflow-y'] = 'hidden';
		e.target.style.height = 'auto';
		e.target.style.height = e.target.scrollHeight + 'px';
	}

	// 原始方法（业务逻辑）：this 为 Vue 实例；子类可针对性重写。
	async get_data() {
		const hashParams = wkr_get_hash_params();
		const props = Object.assign( {}, typeof module_data !== 'undefined' ? module_data : {}, hashParams );
		delete props.module;

		// 切换 type 时阻止本实例发请求：外壳照插件 post_form 例外会重新 embed 模块，
		// 新实例按新模板读入新 type；这里若抢先按旧模板请求新 type 会挂错字段（照搬插件的同名守卫）。
		// 请求类型只读 hash：module_data 恒有 post_type，若从合并后的 props 取会遮蔽 hash 的 type（插件口径）。
		const requestedType = hashParams.type || hashParams.post_type || false;
		const postId = Number( props.post_id ) || 0;
		// 弹窗内嵌时 hash 仍是列表页的筛选参数，post_type 是列表筛选而非表单类型切换信号；
		// 已带 post_id 说明在编辑既有文章，类型由文章自身决定，不受列表 hash 干扰。
		if ( postId === 0 && requestedType && requestedType !== this.current_type ) {
			return;
		}

		this.loading = true;
		this.data_ready = false;
		const params = { post_type: this.current_type };
		if ( postId > 0 ) {
			params.id = postId;
		}

		try {
			const data = await wkr_query( 'post/edit', params );
			this.has_error = false;
			this.init_data( data || {} );
			this.data_ready = true;
		} catch ( error ) {
			this.has_error = true;
			this.msg = ( error && error.message ) || 'Failed to load post';
			// 原文已有待审副本：后端回传完整编辑链接，前端只消费，链接形式改动无需同步改前端。
			const editUrl = error && error.errors ? String( error.errors.revision_edit_url || '' ) : '';
			if ( editUrl ) {
				this.revisionEditLink = editUrl;
			}
		} finally {
			this.loading = false;
		}
	}

	init_data( data ) {
		this.post = Vue.reactive( data.post || {} );
		this.meta = data.meta || {};
		this.terms = data.terms || {};
		this.term_options = data.term_options || {};

		// 附件 URL 由 Edit 查询按 option 中的 OSS 节点生成；meta 里只存附件 ID。
		this.thumbnail = data.thumbnail || '';
		this.file_id = Number( data.file_id || 0 );
		this.file_url = data.file_url || '';

		if ( this.post.post_title === 'Auto-draft' ) {
			this.post.post_title = '';
		}
	}

	async submit_data() {
		const post = {
			ID: this.post.ID || 0,
			post_type: this.post.post_type || this.current_type,
			post_title: this.post.post_title || '',
			post_content: this.post.post_content || '',
			post_excerpt: this.post.post_excerpt || '',
			post_name: this.post.post_name || '',
		};
		const payload = {
			post: post,
			meta: this.get_meta_data(),
			wnd_meta: this.get_wnd_meta_data(),
			term: this.get_term_data(),
			// 正文引用的附件 ID，供后端后期清理「已上传但正文未使用」的附件。
			attachments: this.extractImageDataIds( post.post_content ),
		};

		this.submitting = true;
		try {
			const result = await wkr_action( this.action, payload );
			this.submit_res = result || {};
			this.has_error = false;
			this.msg = 'Saved';
			this.revisionEditLink = '';
			// 详情链接由后端回传（slug 由服务端生成或去重），前端只消费。
			this.link = ( result && result.post_url ) || '';
		} catch ( error ) {
			this.has_error = true;
			this.msg = wkr_format_api_error( error );
		} finally {
			this.submitting = false;
		}
	}

	// 从正文提取所有 img[data-id]，后端据此清理已上传但正文未使用的附件。
	extractImageDataIds( htmlString ) {
		const parser = new DOMParser();
		const doc = parser.parseFromString( htmlString || '', 'text/html' );
		const images = doc.querySelectorAll( 'img[data-id]' );
		const dataIds = [];
		images.forEach( img => {
			const id = img.getAttribute( 'data-id' );
			if ( id !== null ) {
				dataIds.push( id );
			}
		} );

		return dataIds;
	}

	// 子类按表单字段返回独立 meta 分区（对齐插件 _wpmeta_）；基类返回 null：
	// 未管理 meta 的表单不提交该分区，避免空对象与 term 分区的「空数组＝清空」语义混淆。
	get_meta_data() {
		return null;
	}

	// 子类按表单字段返回 wnd_meta 子键字典（对齐插件 _meta_），不接受整个 wnd_meta 容器；
	// 基类返回 null：未管理 wnd_meta 子键的表单不提交该分区。
	get_wnd_meta_data() {
		return null;
	}

	// 子类按表单字段返回 term 分区，键为 taxonomy 名、值为 term_taxonomy_id 列表。
	// 基类返回 null：未管理分类的表单不提交该分区，后端按「未提交＝保持不动」处理，
	// 避免空数组被当成「显式清空」而抹掉原有关联。
	get_term_data() {
		return null;
	}

	// 非层级分类法按 slug 提交，对齐插件原版；已有项用 slug，新增项提交输入文本，后端按 WP term_exists 语义解析。
	processTagOptions( termOptions, terms ) {
		const options = ( termOptions || [] ).map( item => ( {
			name: item.name,
			value: item.slug,
		} ) );
		const selected = ( terms || [] ).map( item => item.slug );
		return { options, selected };
	}

	processCatOptions( termOptions, terms ) {
		const selected = [];
		const build = items => items.map( item => {
			const option = {
				name: item.name,
				value: item.term_taxonomy_id,
			};
			if ( terms && terms.some( term => term.term_taxonomy_id === item.term_taxonomy_id ) ) {
				selected.push( item.term_taxonomy_id );
			}
			if ( item.children && item.children.length ) {
				option.children = build( item.children );
			}
			return option;
		} );

		return { options: build( termOptions || [] ), selected };
	}
}
