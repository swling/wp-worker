<div class="settings-form">
	<div v-if="loading" class="notice">加载中…</div>
	<template v-else>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">推广注册佣金</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="number" v-model.trim="form.reg_commission" placeholder="推广链接成功注册后所得佣金" min="0"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">新用户激励</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="number" v-model.trim="form.reg_bonus" placeholder="新注册用户奖励金额" min="0"></div>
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
