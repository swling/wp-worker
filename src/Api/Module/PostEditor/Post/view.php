<div class="post-editor">
	<div v-if="loading" class="notice"><?= __( 'Loading…', 'wkr' ) ?></div>
	<div v-else-if="error" class="notification is-danger is-light">{{ error }}</div>
	<template v-else>
		<div class="field">
			<label class="label"><?= __( 'Title', 'wkr' ) ?></label>
			<div class="control"><input class="input" type="text" v-model.trim="form.post_title"></div>
			<p class="help is-danger" v-if="fieldErrors.post_title">{{ fieldErrors.post_title }}</p>
		</div>
		<div class="field">
			<label class="label"><?= __( 'Status', 'wkr' ) ?></label>
			<div class="select"><select v-model="form.post_status">
				<option value="publish"><?= __( 'Published', 'wkr' ) ?></option>
				<option value="draft"><?= __( 'Draft', 'wkr' ) ?></option>
				<option value="pending"><?= __( 'Pending review', 'wkr' ) ?></option>
			</select></div>
			<p class="help is-danger" v-if="fieldErrors.post_status">{{ fieldErrors.post_status }}</p>
			<p class="help"><?= __( 'Saved as pending without publish capability', 'wkr' ) ?></p>
		</div>
		<div class="field">
			<label class="label"><?= __( 'Excerpt', 'wkr' ) ?></label>
			<div class="control"><textarea class="textarea" v-model="form.post_excerpt" rows="2"></textarea></div>
			<p class="help is-danger" v-if="fieldErrors.post_excerpt">{{ fieldErrors.post_excerpt }}</p>
		</div>
		<div class="field">
			<label class="label"><?= __( 'Content', 'wkr' ) ?></label>
			<div class="control"><textarea class="textarea content-area" v-model="form.post_content" rows="14"></textarea></div>
			<p class="help is-danger" v-if="fieldErrors.post_content">{{ fieldErrors.post_content }}</p>
		</div>
		<div class="field">
			<label class="label"><?= __( 'Slug', 'wkr' ) ?></label>
			<div class="control"><input class="input" type="text" v-model.trim="form.post_name"
				placeholder="<?= esc_attr__( 'Leave empty to generate automatically', 'wkr' ) ?>"></div>
			<p class="help is-danger" v-if="fieldErrors.post_name">{{ fieldErrors.post_name }}</p>
		</div>

		<template v-for="( nodes, taxonomy ) in flatTerms" :key="taxonomy">
			<div v-if="nodes.length" class="field">
				<label class="label">{{ taxonomy }}</label>
				<div class="term-tree">
					<label v-for="node in nodes" :key="node.id" class="checkbox term-node"
						:style="{ paddingLeft: node.depth * 1.5 + 'rem' }">
						<input type="checkbox" :checked="isChecked( taxonomy, node.id )"
							@change="toggleTerm( taxonomy, node.id )">
						{{ node.name }}
					</label>
				</div>
			</div>
		</template>

		<p v-if="message" class="help is-success">{{ message }}</p>
		<div class="field is-grouped editor-actions">
			<button type="button" class="button is-primary" :class="{ 'is-loading': saving }"
				@click="save"><?= __( 'Save', 'wkr' ) ?></button>
			<button v-if="postId > 0" type="button" class="button is-danger is-light"
				@click="destroy"><?= __( 'Delete', 'wkr' ) ?></button>
		</div>
	</template>
</div>
