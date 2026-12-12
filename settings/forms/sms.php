<div class="settings-form">
	<div v-if="loading" class="notice">加载中…</div>
	<template v-else>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">禁止邮箱注册</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.disable_email_reg" :value='""'> 允许邮箱注册</label>
						<label class="radio"><input type="radio" v-model="form.disable_email_reg" :value='1'> 强制手机注册</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">禁止用户名登录</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.disable_user_login" :value='""'> 开启用户名登录</label>
						<label class="radio"><input type="radio" v-model="form.disable_user_login" :value='1'> 禁止用户名登录</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">启用短信</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.enable_sms" :value='""'> 禁用</label>
						<label class="radio"><input type="radio" v-model="form.enable_sms" :value='1'> 启用</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">短信服务商</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.sms_sp" :value='"Qcloud"'> 腾讯云</label>
						<label class="radio"><input type="radio" v-model="form.sms_sp" :value='"Aliyun"'> 阿里云</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">验证码间隔</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="number" v-model.trim="form.min_verification_interval" placeholder="验证码发送间隔，单位：秒" min="0"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">短信 AppID</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.sms_appid" placeholder="短信 AppID"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">短信签名</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.sms_sign" placeholder="短信签名"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">注册短信模板 ID</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.sms_template_r" placeholder="注册短信模板 ID"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">验证码短信模板 ID</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.sms_template_v" placeholder="验证码短信模板 ID"></div>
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
