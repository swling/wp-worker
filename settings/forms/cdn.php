<div class="settings-form">
	<div v-if="loading" class="notice">加载中…</div>
	<template v-else>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">启用 CDN</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.enable_cdn" :value='""'> 禁用</label>
						<label class="radio"><input type="radio" v-model="form.enable_cdn" :value='1'> 启用</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">CDN URL</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="url" v-model.trim="form.cdn_url" placeholder="对象存储节点完整 URL（不要忘了 https:// ）"></div>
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
