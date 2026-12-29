/**
 * 列表筛选基类：照搬插件 static/js/main.js 的 VueClass 与 static/js/dashboard.js 的 Filter，
 * 只做本项目的全局函数前缀对齐（wnd_ → wkr_），方法名、参数环与生命周期一律保持插件源码。
 *
 * 依赖顺序：wkr.js → filter.js → 各模块 .vue 内联脚本。
 * VueClass 是 Filter 的父类（插件里由 main.js 提供），一并放在这里，
 * 模块脚本只需 extends Filter 即可拿到 parseHash / update_filter / is_active / timeToString。
 *
 */

/**
 * 以 class 的方式编写 Vue 代码，方便继承。照搬插件 main.js:1105。
 */
class VueClass {
	// 将类转换为 Vue 组件对象
	toVueComponent() {
		const self = this;
		return {
			template: this.template,
			data() {
				return self.data();
			},
			methods: self.methods(),
			watch: self.watch(),
			computed: self.computed(),
			components: self.components(),
			created() {
				self.created.call(this);
			},
			mounted() {
				self.mounted.call(this);
			},
			updated() {
				self.updated.call(this);
			},
			beforeUnmount() {
				self.beforeUnmount.call(this);
			},
		};
	}

	// 自动扫描本类中所有方法，排除 vue 固有方法后，作为 methods，其中方法中的 this 仍为 vue 实例。
	methods() {
		const out = {};
		const visited = new Set();
		const reserved = new Set([
			'constructor', 'data', 'methods', 'watch', 'components', 'template',
			'created', 'mounted', 'updated', 'beforeMount', 'beforeUpdate',
			, 'beforeUnmount', 'unmounted', 'toVueComponent', 'unmount'
		]);

		let proto = Object.getPrototypeOf(this);
		while (proto && proto !== Object.prototype) {
			const names = Object.getOwnPropertyNames(proto);
			for (const name of names) {
				if (visited.has(name)) continue; // 防止子类覆盖父类后又重复注册
				if (reserved.has(name)) continue;

				const descriptor = Object.getOwnPropertyDescriptor(proto, name);
				if (typeof descriptor.value === 'function') {
					visited.add(name);
					out[name] = function (...args) {
						return descriptor.value.apply(this, args); // `this` 是 Vue 实例
					};
				}
			}

			proto = Object.getPrototypeOf(proto); // 往上递归
		}

		return out;
	}

	// 定义 vue 数据
	data() {
		return {}
	}

	// 生命周期钩子
	created() { }

	mounted() { }

	beforeUnmount() { }

	updated() { }

	// 注册的子组件
	components() { }

	// 计算属性
	computed() { }

	// 监听
	watch() { }

	// 销毁组件（Vue 实例的卸载由 wkr_mount_vue 的 MutationObserver 负责）
	unmount() { }
}

/**
 * 列表共用分页导航：previous / next 作为 nav 直属子元素（Bulma 标准结构），
 * 与中间的页码区三分空间，左右按钮等高对齐。列表只做上一页/下一页，不查总数。
 * 两个列表模板共用此组件，不再各写一份导航 HTML。
 */
const WkrPagination = {
	props: {
		paged: { type: [Number, String], default: 1 },
		number: { type: [Number, String], default: 0 },
		perPage: { type: [Number, String], default: 0 },
	},
	emits: ['turn'],
	template: `
		<nav class="pagination is-centered">
			<a class="pagination-previous" v-if="Number(paged) >= 2" @click="$emit('turn', Number(paged) - 1)">←</a>
			<a class="pagination-next" v-if="Number(number) >= Number(perPage)" @click="$emit('turn', Number(paged) + 1)">→</a>
			<ul class="pagination-list">
				<li><span class="is-size-7 has-text-grey">{{ paged }}</span></li>
			</ul>
		</nav>
	`,
};

/**
 * 列表共用搜索框：搜索生效后，搜索词在 input 内变成带删除按钮的 tag，输入框清空待下次输入。
 * 与 post-form.js 的 TagsInput 同形；搜索与清空都交回列表模块走 update_filter，保持 hash 参数环一致。
 */
const WkrSearchBox = {
	props: {
		keyword: { type: String, default: '' },
		placeholder: { type: String, default: '' },
	},
	emits: ['search'],
	data() {
		return { input: '', pendingDelete: false };
	},
	watch: {
		keyword() {
			this.pendingDelete = false;
		},
	},
	mounted() {
		this.injectStyles();
	},
	template: `
		<div class="field has-addons has-addons-right mb-2">
			<div class="control is-expanded">
				<div class="input is-small wkr-search-input">
					<span class="tag mb-0" :class="[\`is-\${wkr.color.second}\`, pendingDelete ? '' : 'is-light']" v-if="keyword">
						{{ keyword }}<a class="delete is-small" @click.prevent="clear"></a>
					</span>
					<input class="input is-small" type="text" v-model="input" :placeholder="placeholder" @keyup.enter="submit" @keydown="handleKeydown" @blur="handleBlur">
				</div>
			</div>
			<div class="control">
				<button class="button is-small" :class="\`is-\${wkr.color.primary}\`" type="button" @click="submit">
					<span class="icon"><i class="fas fa-search"></i></span>
				</button>
			</div>
		</div>
	`,
	methods: {
		submit() {
			const keyword = this.input.trim();
			this.input = '';
			this.pendingDelete = false;
			this.$emit('search', keyword);
		},
		clear() {
			this.pendingDelete = false;
			this.$emit('search', '');
		},
		handleKeydown( e ) {
			if ( e.key !== 'Backspace' || this.input !== '' || ! this.keyword ) {
				return;
			}
			e.preventDefault();
			if ( this.pendingDelete ) {
				this.clear();
			} else {
				this.pendingDelete = true;
			}
		},
		handleBlur() {
			this.pendingDelete = false;
		},
		injectStyles() {
			const style = document.createElement('style');
			style.textContent = `
.wkr-search-input {
  display: flex;
  align-items: center;
  gap: 0.35em;
  padding: 0 0.45em;
}
.wkr-search-input .input {
  border: none;
  box-shadow: none;
  height: auto;
  padding: 0;
  flex: 1;
  min-width: 6rem;
}
.wkr-search-input .input:focus { outline: none; box-shadow: none; }
.wkr-search-input .tag { display: flex; align-items: center; }
`;
			document.head.appendChild(style);
		},
	},
};

/**
 * 列表筛选基类：照搬插件 dashboard.js:173。
 *
 * hash 参数环、筛选写回、高度过渡都沿用插件写法；本项目的对齐点只有两处：
 * funTransitionHeight/trs_time → wkr_transition_height/wkr_transition_time、wnd_ 全局函数 → wkr_ 前缀（wkr.js 已提供同形函数）。
 * 每页条数 number 由后端模块直接下发到 module_data.param，不再像插件那样单独注入全局变量。
 */
class Filter extends VueClass {

	// dom APP 挂载点的父节点（动态调整高度需要）
	parent_node = null;

	// string 组件模板：留空则使用挂载点内部 dom
	template = ``;

	// 初始参数
	init_param = {};

	// 当前 Vue 实例对应的 module，仅用于判断模块是否切换
	current_module = null;

	constructor(container) {
		super(container);
		this.parent_node = document.querySelector(container).parentNode;

		// 保存当前实例对应的 module
		this.current_module = wkr_get_hash_param('module');

		// 初始参数：number / status / context 等由后端模块下发，前端只补翻页缺省。
		this.init_param = Object.assign({
			paged: 1,
		}, module_data.param);
	}

	// 定义 vue 数据
	data() {
		return {
			init_param: this.init_param,
			param: structuredClone(this.init_param),
			parent_node: this.parent_node,
			current_module: this.current_module,
		};
	}

	// 生命周期钩子
	created() { }
	// 列表模块共用分页与搜索组件，模板只写 <wkr-pagination> / <wkr-search-box> 标签。
	components() {
		return { WkrPagination: WkrPagination, WkrSearchBox: WkrSearchBox };
	}
	computed() { }

	mounted() {
		this.query();
		window.addEventListener("hashchange", this.parseHash);
	}

	beforeUnmount() {
		console.log("触发销毁：vue filter 基类");
		window.removeEventListener("hashchange", this.parseHash);
	}

	watch() {
		return {
			param: {
				handler(newVal, oldVal) {
					this.query();
				},
				deep: true // 启用深度监听
			}
		};
	}

	updated() {
		this.$nextTick(() => {
			wkr_transition_height(this.parent_node, wkr_transition_time);
		});
	}

	// 原始方法（业务逻辑）这里的 this 为 Vue 实例。将 methods 中的方法抽离出来的原因是，方便子类针对性重写
	parseHash() {
		const obj = wkr_get_hash_params();

		// module 与当前实例不同，说明正在切换 Vue（Vue卸载滞后于 hash 监听触发请求，因此需要拦截）
		const _module = obj.module || null;
		if (_module !== this.current_module) {
			return;
		}
		delete obj.module;

		this.param = Object.keys(obj).length ? obj : this.init_param;
	}

	update_filter(key, value, remove_args = []) {
		let remove_keys = ['ajax_type'];
		const param = JSON.parse(JSON.stringify(this.param));
		if (value) {
			param[key] = value;
		} else {
			delete param[key];
			remove_keys.push(key);
		}
		if (remove_args) {
			remove_args.forEach((key) => {
				delete param[key];
				remove_keys.push(key);
			});
		}
		// 非 翻页的其他查询，则重置页面
		if ("paged" != key && param.paged) {
			param.paged = "1";
		}
		// 参数重复时，无法触发 hash 变化，但仍然应该响应用户的点击（此时：点击 = 刷新）
		if (JSON.stringify(param) === JSON.stringify(this.param)) {
			return this.query();
		}
		wkr_update_url_hash(param, remove_keys);
	}

	is_active(key, value) {
		if (!this.param[key] || 'undefined' == typeof this.param[key]) {
			return ('any' == value || !value) ? "is-active" : "";
		}
		return this.param[key] == value ? "is-active" : "";
	}

	timeToString(timestamp) {
		return wkr_time_to_string(timestamp);
	}

	async query() { }
}

/**
 * 时间格式化：照搬插件 dashboard.js:329-361，仅换 wkr_ 前缀。
 */
function wkr_time_to_date(timestamp) {
	// 创建一个新的Date对象，使用时间戳作为参数（以毫秒为单位）
	const date = new Date(timestamp * 1000);
	const year = date.getFullYear();
	const month = (date.getMonth() + 1).toString().padStart(2, '0');
	const day = date.getDate().toString().padStart(2, '0');
	const hours = date.getHours().toString().padStart(2, '0');
	const minutes = date.getMinutes().toString().padStart(2, '0');
	const seconds = date.getSeconds().toString().padStart(2, '0');

	let now = new Date();
	if (date.getFullYear() === now.getFullYear()) {
		return `${month}-${day} ${hours}:${minutes}:${seconds}`;
	} else {
		return `${year}-${month}-${day} ${hours}:${minutes}:${seconds}`;
	}
}

function wkr_time_to_string(timestamp) {
	let date = new Date(timestamp * 1000),
		now = new Date(), diff = now - date, minutes = Math.floor(diff / 60000), hours = Math.floor(minutes / 60), days = Math.floor(hours / 24);

	if (date.getFullYear() === now.getFullYear() && date.getMonth() === now.getMonth() && date.getDate() === now.getDate()) {
		if (hours === 0) {
			return minutes + " minutes ago";
		} else if (hours < 24) {
			return hours + " hours ago";
		} else {
			return date.toDateString();
		}
	} else {
		return wkr_time_to_date(timestamp);
	}
}
