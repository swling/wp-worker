<div class="settings-form">
	<div v-if="loading" class="notice">加载中…</div>
	<template v-else>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">前端页面</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="number" v-model.trim="form.front_page" placeholder="页面 ID" min="0"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">用户协议页面</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="number" v-model.trim="form.agreement" placeholder="页面 ID" min="0"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">默认头像</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="url" v-model.trim="form.default_avatar_url" placeholder="默认用户头像地址"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">前端最大上传（KB）</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="number" v-model.trim="form.max_upload_size" placeholder="默认 2048，不得大于服务器设置" min="0"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">最大置顶文章数量</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="number" v-model.trim="form.max_stick_posts" placeholder="限制置顶文章数量" min="0"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">主色调</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><div class="select is-fullwidth"><select v-model="form.primary_color">
						<option :value='"primary"'>primary</option>
						<option :value='"success"'>success</option>
						<option :value='"info"'>info</option>
						<option :value='"link"'>link</option>
						<option :value='"warning"'>warning</option>
						<option :value='"danger"'>danger</option>
						<option :value='"dark"'>dark</option>
						<option :value='"black"'>black</option>
						<option :value='"light"'>light</option>
					</select></div></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">辅色调</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><div class="select is-fullwidth"><select v-model="form.second_color">
						<option :value='"primary"'>primary</option>
						<option :value='"success"'>success</option>
						<option :value='"info"'>info</option>
						<option :value='"link"'>link</option>
						<option :value='"warning"'>warning</option>
						<option :value='"danger"'>danger</option>
						<option :value='"dark"'>dark</option>
						<option :value='"black"'>black</option>
						<option :value='"light"'>light</option>
					</select></div></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">语言包</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.disable_locale" :value='""'> 启用</label>
						<label class="radio"><input type="radio" v-model="form.disable_locale" :value='1'> 禁用</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">启用多语言</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.enable_multi_language" :value='1'> 启用</label>
						<label class="radio"><input type="radio" v-model="form.enable_multi_language" :value='""'> 禁用</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">WP 后台优化</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.enable_admin_optimization" :value='1'> 启用</label>
						<label class="radio"><input type="radio" v-model="form.enable_admin_optimization" :value='""'> 禁用</label>
					</div>
					<p class="help">针对数据较多的站点，优化后台文章列表、用户列表等加载速度</p>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">Rest Nonce</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.disable_rest_nonce" :value='""'> 启用</label>
						<label class="radio"><input type="radio" v-model="form.disable_rest_nonce" :value='1'> 禁用</label>
					</div>
					<p class="help">采用其他身份校验或跨域操作时可能需要禁用</p>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">记录插件错误日志</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.enable_error_log" :value='1'> 启用</label>
						<label class="radio"><input type="radio" v-model="form.enable_error_log" :value='""'> 禁用</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label"></div>
			<div class="field-body"><div class="field"><div class="control">
				<button type="button" class="button is-primary" :class="{ 'is-loading': saving }" @click="save">保存</button>
				<p v-if="message" class="help is-success">{{ message }}</p>
				<p v-if="error" class="help is-danger">{{ error }}</p>
			</div></div></div>
		</div>
	</template>
</div>
