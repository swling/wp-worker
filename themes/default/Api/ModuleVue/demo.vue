<div id="demo-app" v-cloak>
	<section class="box">
		<h2 class="title is-5">{{ i18n.title }}</h2>
		<p class="is-size-7">{{ i18n.intro }}</p>
		<form class="mt-3" @submit.prevent="callAction">
			<div class="field has-addons">
				<div class="control is-expanded">
					<input class="input" v-model="message" :placeholder="i18n.message">
				</div>
				<div class="control">
					<button class="button" :class="`is-${wkr.color.primary}`" :disabled="busy">{{ i18n.send }}</button>
				</div>
			</div>
		</form>
		<pre class="mt-3" v-if="result">{{ result }}</pre>
	</section>
</div>
<script>
{
	// 主题 Vue 模块：module_data 由后端 build 前置内联注入；提交调用同主题的 extra action。
	// 收尾用 wkr_mount_vue，节点被容器覆盖时自动卸载旧实例。
	const seed = typeof module_data === 'undefined' ? {} : module_data;
	const parent = document.querySelector('#demo-app').parentNode;

	const options = {
		data() {
			return {
				i18n: seed.i18n || {},
				busy: false,
				message: '',
				result: '',
			};
		},
		methods: {
			// 主题动作走统一的 wkr_action 封装：路径首段 'extra/' 会被提到 type 之前。
			// 这里调用同主题的 extra/demo 动作，验证主题 action 的往返。
			async callAction() {
				this.busy   = true;
				this.result = '';

				try {
					const data = await wkr_action( 'extra/demo', { message: this.message } );

					this.result = JSON.stringify( data, null, 2 );
				} catch ( error ) {
					this.result = error.message || String( error );
				} finally {
					this.busy = false;
				}
			},
		},
		updated() {
			wkr_transition_height( parent, wkr_transition_time );
		},
	};

	wkr_mount_vue( '#demo-app', options );
}
</script>
