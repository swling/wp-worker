<style>
	#account-form-app .field.is-horizontal > .field-label {
		flex: 0 0 8rem;
	}
	#account-form-app .field.is-horizontal > .field-label .label {
		margin-bottom: 0;
	}
	#account-form-app .required {
		color: #f14668;
		margin-right: 0.25rem;
	}
	#account-form-app .field.is-horizontal > .field-body {
		flex: 1 1 auto;
	}
	#account-form-app .field-body .control-label {
		display: flex;
		align-items: center;
		height: 2.25em;
	}
</style>
<div id="account-form-app" v-cloak>
	<form ref="formRef" @submit.prevent="handle_submit">
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label"><span class="required">*</span>{{ i18n.currentPassword }}</label></div>
			<div class="field-body">
				<input class="input" :type="showPassword ? 'text' : 'password'" v-model="currentPassword" autocomplete="current-password" required>
			</div>
		</div>

		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label"><span class="required">*</span>{{ i18n.newPassword }}</label></div>
			<div class="field-body">
				<input class="input" :type="showPassword ? 'text' : 'password'" v-model="newPassword" autocomplete="new-password" required>
			</div>
		</div>

		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label"><span class="required">*</span>{{ i18n.confirmPassword }}</label></div>
			<div class="field-body">
				<input class="input" :type="showPassword ? 'text' : 'password'" v-model="confirmPassword" autocomplete="new-password" required>
			</div>
		</div>

		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label"></label></div>
			<div class="field-body">
				<div class="control-label">
					<label class="checkbox">
						<input type="checkbox" v-model="showPassword">
						{{ showPassword ? i18n.hidePassword : i18n.showPassword }}
					</label>
				</div>
			</div>
		</div>

		<div class="field is-grouped is-grouped-centered">
			<div class="control">
				<button class="button is-primary" type="submit" :disabled="busy" :class="{ 'is-loading': busy }">
					{{ i18n.save }}
				</button>
			</div>
		</div>
	</form>
	<div class="notification is-success is-light has-text-centered mt-3" :class="{ 'is-danger': has_error }" v-show="msg">
		<p>{{ msg }}</p>
	</div>
</div>
<script>
{
	const seed = typeof module_data === 'undefined' ? {} : module_data;
	const parent = document.querySelector('#account-form-app').parentNode;
	const options = {
		data() {
			return {
				currentPassword: '',
				newPassword: '',
				confirmPassword: '',
				showPassword: false,
				i18n: seed.i18n || {},
				busy: false,
				msg: '',
				has_error: false,
			};
		},
		methods: {
			handle_submit() {
				const form = this.$refs.formRef;
				if ( ! form ) {
					return;
				}
				let isValid = true;
				form.querySelectorAll( '[required]' ).forEach( field => {
					if ( ! field.value || ! String( field.value ).trim() ) {
						isValid = false;
					}
				} );
				if ( isValid ) {
					this.submit();
				}
			},
			async submit() {
				if ( this.busy ) {
					return;
				}

				this.busy = true;
				this.has_error = false;
				this.msg = '';
				try {
					await wkr_action( 'user/update-password', {
						user: {
							current_password: this.currentPassword,
							password: this.newPassword,
							password_confirmation: this.confirmPassword,
						},
					} );
					this.currentPassword = '';
					this.newPassword = '';
					this.confirmPassword = '';
					this.msg = this.i18n.saved;
				} catch ( e ) {
					this.has_error = true;
					this.msg = wkr_format_api_error( e );
				} finally {
					this.busy = false;
				}
			},
		},
		updated() {
			this.$nextTick( () => {
				wkr_transition_height( parent, wkr_transition_time );
			} );
		},
	};

	wkr_mount_vue( '#account-form-app', options );
}
</script>
