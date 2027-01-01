<style>
	#user-status-form-app .status-options {
		display: flex;
		flex-wrap: wrap;
		justify-content: center;
		gap: 0.5rem 0.9rem;
	}
	#user-status-form-app .status-option {
		display: inline-flex;
		align-items: center;
		cursor: pointer;
	}
	#user-status-form-app .status-option input {
		margin-right: 0.35rem;
		accent-color: #f14668;
	}
</style>
<div id="user-status-form-app" v-cloak>
	<form @submit.prevent="submit">
		<div v-if="error" class="notification is-danger is-light is-small">
			<button class="delete" type="button" :aria-label="i18n.cancel" @click="error = ''"></button>
			{{ error }}
		</div>

		<div class="field is-grouped is-grouped-centered">
			<div class="control status-options">
				<label class="status-option">
					<input type="radio" name="user_status" value="banned" v-model="selected">
					<span>{{ i18n.ban }}</span>
				</label>
				<label class="status-option">
					<input type="radio" name="user_status" value="active" v-model="selected">
					<span>{{ i18n.unban }}</span>
				</label>
			</div>
		</div>

		<div class="field is-grouped is-grouped-centered mt-4">
			<div class="control">
				<button class="button is-small" type="submit" :disabled="busy" :class="[ `is-${wkr.color.primary}`, { 'is-loading': busy } ]">
					{{ busy ? i18n.submitting : i18n.submit }}
				</button>
			</div>
			<div class="control">
				<button class="button is-small" type="button" @click="close">{{ i18n.cancel }}</button>
			</div>
		</div>
	</form>
</div>
<script>
{
	const seed = typeof module_data === 'undefined' ? {} : module_data;
	const parent = document.querySelector('#user-status-form-app').parentNode;

	const options = {
		data() {
			return {
				userId: seed.user_id || 0,
				selected: seed.current_status || 'active',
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

				this.busy = true;
				this.error = '';

				try {
					await wkr_action('admin/update-user-status', {
						user: { ID: this.userId, status: this.selected },
					});

					window.dispatchEvent(new CustomEvent('wkr:user-updated', {
						detail: { user_id: this.userId, status: this.selected },
					}));
					wkr_reset_modal();
				} catch (e) {
					this.error = e.message || String(e);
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

	wkr_mount_vue('#user-status-form-app', options);
}
</script>
