<div class="settings-form">
	<div v-if="loading" class="notice">加载中…</div>
	<template v-else>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">沙箱调试</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.payment_sandbox" :value='""'> 生产环境</label>
						<label class="radio"><input type="radio" v-model="form.payment_sandbox" :value='1'> 沙箱调试</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">当面付接口</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.alipay_qrcode" :value='""'> 常规接口</label>
						<label class="radio"><input type="radio" v-model="form.alipay_qrcode" :value='1'> 当面付接口</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">支付宝APP ID</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.alipay_appid" placeholder="支付宝APP ID"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">支付宝根证书序列号</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.alipay_root_cert_sn" placeholder="支付宝根证书序列号"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">应用公钥证书序列号</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.alipay_app_cert_sn" placeholder="应用公钥证书序列号"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">应用私钥</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><textarea class="textarea" v-model="form.alipay_app_private_key" placeholder="应用私钥"></textarea></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">支付宝公钥</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><textarea class="textarea" v-model="form.alipay_public_key" placeholder="支付宝公钥"></textarea></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">商户ID</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.wechat_mchid" placeholder="微信支付商户号"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">默认AppID</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.wechat_appid" placeholder="站内 web 支付对应的 AppID"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">APIv3密钥</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.wechat_apikey" placeholder="APIv3密钥"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">API证书序列号</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.wechat_apicert_sn" placeholder="API证书序列号"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">商户私钥</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><textarea class="textarea" v-model="form.wechat_private_key" placeholder="apiclient_key.pem 的文本"></textarea></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">REST API Client ID</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.paypal_clientid" placeholder="PayPal Client ID"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">REST API Secret</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.paypal_secret" placeholder="PayPal Secret"></div>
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
