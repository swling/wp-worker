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
 * - 提交改为结构化分区 { post, meta, term }，不再用 _post_ / _wpmeta_ / _term_ 前缀；
 * - meta / term 的键直接用项目 Schema 声明的 taxonomy 名；层级分类法提交 term_taxonomy_id，
 *   非层级分类法提交 slug（对齐插件原版），与后端按 hierarchical 分流的值格式契约一致。
 *
 * TODO（尚未移植的能力，留空但不发无效请求）：
 * - 文件上传：thumbnail-card / file-uploader 只展示已有 URL，上传与删除接口未落地；
 * - 富文本编辑器：rich-editor 暂为 textarea，TinyMCE 与正文内图片上传未落地；
 * - 付费附件：paid-content 的价格字段可用，附件上传与 SKU 弹窗未落地；
 * - 提交结果链接：post/insert 只返回 ID，详情链接待 permalink 层下发。
 */

// ********************************* 富文本编辑器（TODO：TinyMCE 与图片上传未移植）
const RichEditor = {
	props: {
		modelValue: { type: String, default: '' },
	},
	emits: ['update:modelValue'],
	template: `
<textarea class="textarea" :value="modelValue" placeholder="Content" @input="$emit('update:modelValue', $event.target.value)"></textarea>`,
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

// ********************************* 缩略图（TODO：文件上传未移植，只展示已有 URL）
const ThumbnailCard = {
	props: {
		imgWidth: { type: Number, default: 100 },
		imgHeight: { type: Number, default: 100 },
		thumbnail: { type: String, default: '' },
	},
	template: `
<div style="width:100%">
  <div class="thumbnail-drop-area" :style="{ width: imgWidth + 'px', height: imgHeight + 'px' }">
    <img v-if="thumbnail" :src="thumbnail" style="object-fit:cover;display:block;cursor:pointer" :width="imgWidth" :height="imgHeight" />
    <span v-else class="is-size-7 has-text-grey">TODO: thumbnail upload</span>
  </div>
</div>`,
};

// ********************************* 附件上传（TODO：上传/删除接口未移植，只展示已有 URL）
const FileUploader = {
	props: {
		file_id: { type: Number, default: 0 },
		file_url: { type: String, default: '' },
	},
	template: `
<div class="file has-name is-fullwidth is-normal">
  <div class="file-label">
    <span class="file-name">
      <a v-if="file_url" :href="file_url" target="_blank"><i class="fas fa-download"></i> ……</a>
      <span v-else class="is-size-7 has-text-grey">TODO: file upload</span>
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
	components: { PostPriceInput, FileUploader },
	props: {
		price: { type: [Number, String], default: 0 },
		file_id: { type: Number, default: 0 },
		file_url: { type: String, default: '' },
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
        <file-uploader :file_id="file_id" :file_url="file_url" />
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

			parent_node: this.parent_node,
			action: this.action,
			current_type: this.current_type,

			loading: true,
			data_ready: false,
			submitting: false,
			submit_res: {},

			has_error: false,
			link: '',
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
		if ( requestedType && requestedType !== this.current_type ) {
			return;
		}

		this.loading = true;
		this.data_ready = false;
		const params = { post_type: this.current_type };
		if ( props.post_id && Number( props.post_id ) > 0 ) {
			params.id = Number( props.post_id );
		}

		try {
			const data = await wkr_query( 'post/edit', params );
			this.has_error = false;
			this.init_data( data || {} );
			this.data_ready = true;
		} catch ( error ) {
			this.has_error = true;
			this.msg = ( error && error.message ) || 'Failed to load post';
		} finally {
			this.loading = false;
		}
	}

	init_data( data ) {
		this.post = Vue.reactive( data.post || {} );
		this.meta = data.meta || {};
		this.terms = data.terms || {};
		this.term_options = data.term_options || {};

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
			term: this.get_term_data(),
		};

		this.submitting = true;
		try {
			const result = await wkr_action( this.action, payload );
			this.submit_res = result || {};
			this.has_error = false;
			this.msg = 'Saved';
			// TODO: post/insert 只返回 ID，详情链接待 permalink 层下发后在此填充 this.link。
			this.link = '';
		} catch ( error ) {
			this.has_error = true;
			this.msg = ( error && error.message ) || 'Failed to save post';
		} finally {
			this.submitting = false;
		}
	}

	// 子类按表单字段返回 meta 分区。
	get_meta_data() {
		return {};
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
