<div class="settings-form">
	<div v-if="loading" class="notice">加载中…</div>
	<template v-else>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">阿里云DM发信地址</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="email" v-model.trim="form.aliyun_dm_account" placeholder="阿里云邮件推送发件地址"></div>
					<p class="help">配置后会接管默认 wp_mail 函数，且不支持附件</p>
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
