<style>
	#post-status-form-app .status-options {
		display: flex;
		flex-wrap: wrap;
		justify-content: center;
		gap: 0.5rem 0.9rem;
	}

	#post-status-form-app .status-option {
		display: inline-flex;
		align-items: center;
		cursor: pointer;
	}

	#post-status-form-app .status-option input {
		margin-right: 0.35rem;
		accent-color: #f14668;
	}
</style>
<div id="post-status-form-app" v-cloak>
	<form @submit.prevent="submit">
		<div v-if="error" class="notification is-danger is-light is-small">
			<button class="delete" type="button" :aria-label="i18n.cancel" @click="error = ''"></button>
			{{ error }}
		</div>

		<div class="field is-grouped is-grouped-centered">
			<div class="control status-options">
				<label v-for="status in statuses" :key="status.value" class="status-option">
					<input type="radio" name="post_status" :value="status.value" v-model="selected">
					<span>{{ status.label }}</span>
				</label>
			</div>
		</div>

		<div class="field is-grouped is-grouped-centered mt-3">
			<div class="control">
				<button class="button" type="submit" :disabled="busy" :class="[ `is-${wkr.color.primary}`, { 'is-loading': busy } ]">
					{{ busy ? i18n.submitting : i18n.submit }}
				</button>
			</div>
			<div class="control">
				<button class="button" type="button" @click="close">{{ i18n.cancel }}</button>
			</div>
		</div>
	</form>
</div>
<script>
	{
		const seed = typeof module_data === 'undefined' ? {} : module_data;
		const parent = document.querySelector('#post-status-form-app').parentNode;

		const options = {
			data() {
				return {
					postId: seed.post_id || 0,
					statuses: seed.statuses || [],
					selected: seed.current_status || '',
					i18n: seed.i18n || {},
					busy: false,
					error: '',
				};
			},
			methods: {
				async submit() {
					if (this.busy) {
						return;
					}
					if (!this.selected) {
						this.error = this.i18n.required || 'Please select a status';
						return;
					}

					this.busy = true;
					this.error = '';

					try {
						await wkr_action('post/update-status', {
							post: { ID: this.postId, post_status: this.selected },
						});

						window.dispatchEvent(new CustomEvent('wkr:post-status-changed', {
							detail: { post_id: this.postId, post_status: this.selected },
						}));
						wkr_reset_modal();
					} catch (e) {
						this.error = wkr_format_api_error(e);
						this.busy = false;
					}
				},
				close() {
					wkr_reset_modal();
				},
			},
			updated() {
				wkr_transition_height(parent, wkr_transition_time);
			},
		};

		wkr_mount_vue('#post-status-form-app', options);
	}
</script>
