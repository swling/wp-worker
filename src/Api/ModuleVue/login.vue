<style>
	#login-app {
		display: flex;
		justify-content: center;
		padding: 3rem 1rem;
	}

	#login-app .login-form {
		width: 100%;
		max-width: 48rem;
	}

	#login-app .pw-toggle {
		pointer-events: auto;
		cursor: pointer;
		border: 0;
		background: transparent;
		color: #7a7a7a;
	}

	#login-app .pw-toggle:hover {
		color: #363636;
	}

	#login-app .login-form .notification .icon {
		vertical-align: middle;
	}
</style>
<div id="login-app" v-cloak>
	<form class="box login-form" @submit.prevent="submit">
		<div v-if="busy || error" class="notification" :class="busy ? 'is-info is-light' : 'is-danger is-light'">
			<button v-if="error && ! busy" class="delete" type="button" :aria-label="i18n.close" @click="error = ''"></button>
			<template v-if="busy">
				<span class="icon is-small"><i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i></span>
				<span>{{ i18n.submitting }}</span>
			</template>
			<template v-else>{{ error }}</template>
		</div>

		<div class="field">
			<div class="control has-icons-left">
				<input class="input" type="text" v-model.trim="username" autocomplete="username" required :placeholder="i18n.accountHint">
				<span class="icon is-small is-left"><i class="fa-solid fa-user" aria-hidden="true"></i></span>
			</div>
		</div>
		<div class="field">
			<div class="control has-icons-left has-icons-right">
				<input class="input" :type="showPassword ? 'text' : 'password'" v-model="password" autocomplete="current-password" required :placeholder="i18n.password">
				<span class="icon is-small is-left"><i class="fa-solid fa-lock" aria-hidden="true"></i></span>
				<button type="button" class="icon is-small is-right pw-toggle" tabindex="-1" :aria-label="showPassword ? i18n.hide : i18n.show" @click="showPassword = !showPassword">
					<i class="fa-solid" :class="showPassword ? 'fa-eye-slash' : 'fa-eye'" aria-hidden="true"></i>
				</button>
			</div>
		</div>

		<div class="field">
			<button class="button is-fullwidth" type="submit" :disabled="busy" :class="[ `is-${wkr.color.primary}`, { 'is-loading': busy } ]">
				{{ i18n.submit }}
			</button>
		</div>

		<div v-if="registrationEnabled" class="has-text-centered mt-4">
			{{ i18n.noAccount }} <a href="#" @click.prevent="openRegister">{{ i18n.register }}</a>
		</div>
	</form>
</div>
<script>
	{
		const seed = typeof module_data === 'undefined' ? {} : module_data;
		const parent = document.querySelector('#login-app').parentNode;

		const options = {
			data() {
				return {
					i18n: seed.i18n || {},
					registrationEnabled: seed.registrationEnabled === true,
					username: '',
					password: '',
					showPassword: false,
					busy: false,
					error: '',
				};
			},
			methods: {
				openRegister() {
					wkr_ajax_modal('user/register-form');
				},
				async submit() {
					if (this.busy) {
						return;
					}
					this.busy = true;

					try {
						await wkr_action('auth/login', {
							username: this.username,
							password: this.password,
						});

						window.dispatchEvent(new CustomEvent('wkr:logged-in'));
					} catch (e) {
						this.error = e.message || String(e);
						this.busy = false;
					}
				},
			},
			updated() {
				wkr_transition_height( parent, wkr_transition_time );
			},
		};

		wkr_mount_vue('#login-app', options);
	}
</script>
