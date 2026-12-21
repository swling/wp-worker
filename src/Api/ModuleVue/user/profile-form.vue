<style>
	#profile-form-app .field.is-horizontal > .field-label {
		flex: 0 0 8rem;
	}
	#profile-form-app .field.is-horizontal > .field-label .label {
		margin-bottom: 0;
	}
	#profile-form-app .required {
		color: #f14668;
		margin-right: 0.25rem;
	}
	#profile-form-app .field.is-horizontal > .field-body {
		flex: 1 1 auto;
	}
</style>
<div id="profile-form-app" v-cloak>
	<form ref="formRef" @submit.prevent="handle_submit">
		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">{{ i18n.avatar }}</label></div>
			<div class="field-body">
				<thumbnail-card :img-width="96" :img-height="96" :crop-width="400" :crop-height="400"
					:post-parent="0" meta-key="avatar" :thumbnail="avatarUrl"></thumbnail-card>
			</div>
		</div>

		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label"><span class="required">*</span>{{ i18n.name }}</label></div>
			<div class="field-body">
				<input class="input" type="text" v-model="displayName" required>
			</div>
		</div>

		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">{{ i18n.website }}</label></div>
			<div class="field-body">
				<input class="input" type="url" v-model="userUrl">
			</div>
		</div>

		<div class="field is-horizontal">
			<div class="field-label is-normal"><label class="label">{{ i18n.bio }}</label></div>
			<div class="field-body">
				<textarea class="textarea" v-model="description"></textarea>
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
	const parent = document.querySelector('#profile-form-app').parentNode;
	const profile = seed.profile || {};
	const options = {
		components: { ThumbnailCard },
		data() {
			return {
				displayName: profile.display_name || '',
				userUrl: profile.user_url || '',
				description: profile.description || '',
				avatarUrl: profile.avatar_url || '',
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
					await wkr_action( 'user/update-profile', {
						user: {
							display_name: this.displayName,
							user_url: this.userUrl,
							description: this.description,
						},
					} );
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

	wkr_mount_vue( '#profile-form-app', options );
}
</script>
