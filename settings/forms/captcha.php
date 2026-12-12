<div class="settings-form">
	<div v-if="loading" class="notice">加载中…</div>
	<template v-else>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">验证码服务</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.captcha_service" :value='""'> 关闭</label>
						<label class="radio"><input type="radio" v-model="form.captcha_service" :value='"Qcloud"'> 腾讯云</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">AppID / SiteKey</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.captcha_appid" placeholder="AppID / SiteKey"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">AppKey / SiteSecret</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.captcha_appkey" placeholder="AppKey / SiteSecret"></div>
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
