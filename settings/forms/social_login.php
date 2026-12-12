<div class="settings-form">
	<div v-if="loading" class="notice">加载中…</div>
	<template v-else>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">QQ 登录APP ID</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.qq_appid" placeholder="QQ 登录APP ID"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">QQ 登录APP KEY</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.qq_appkey" placeholder="QQ 登录APP KEY"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">Google 登录APP ID</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.google_appid" placeholder="Google 登录APP ID"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">Google 登录APP KEY</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.google_appkey" placeholder="Google 登录APP KEY"></div>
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
