<div class="settings-form">
	<div v-if="loading" class="notice">加载中…</div>
	<template v-else>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">对象存储</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.enable_oss" :value='""'> 禁用</label>
						<label class="radio"><input type="radio" v-model="form.enable_oss" :value='1'> 启用</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">本地文件</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.oss_local_storage" :value='""'> 删除</label>
						<label class="radio"><input type="radio" v-model="form.oss_local_storage" :value='1'> 保留</label>
						<label class="radio"><input type="radio" v-model="form.oss_local_storage" :value='-1'> 前端直传</label>
					</div>
					<p class="help">浏览器直传需设置节点允许跨域</p>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">服务商</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control radio-group">
						<label class="radio"><input type="radio" v-model="form.oss_sp" :value='"Qcloud"'> 腾讯云</label>
						<label class="radio"><input type="radio" v-model="form.oss_sp" :value='"Aliyun"'> 阿里云</label>
					</div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">节点</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="url" v-model.trim="form.oss_endpoint" placeholder="对象存储节点完整 URL（不要忘了 https:// ）"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">节点目录</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.oss_dir" placeholder="本应用在指定存储节点的子目录（留空为根目录）"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">节点 URL</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="url" v-model.trim="form.oss_base_url" placeholder="节点外网 URL（不要忘了 https:// ）"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">私有节点</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="url" v-model.trim="form.oss_endpoint_private" placeholder="私有存储节点完整 URL"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">私有节点 URL</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="url" v-model.trim="form.oss_base_url_private" placeholder="私有节点外网 URL"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">私有链接过期</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.oss_sign_expires" placeholder="单位：秒，留空默认 600"></div>
				</div>
			</div>
		</div>
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">临时 Bucket</label></div>
			<div class="field-body">
				<div class="field">
					<div class="control"><input class="input" type="text" v-model.trim="form.oss_direct_bucket" placeholder="对象储存节点 bucket 名称，用英文逗号区隔多个"></div>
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
