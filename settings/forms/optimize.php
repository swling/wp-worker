<div class="settings-form">
	<div v-if="loading" class="notice">加载中…</div>
	<template v-else>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">转 webp</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.convert_webp" :value='1'> 启用</label>
						<label class="radio"><input type="radio" v-model="form.convert_webp" :value='-1'> 禁用</label>
					</div>
					<p class="help">将上传图片转换为 webp 格式</p>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">webp 质量</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="number" v-model.trim="form.webp_quality" placeholder="0-100" min="0"></div>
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
