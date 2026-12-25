<style>
	#register-app {
		display: flex;
		justify-content: center;
		padding: 0;
	}

	#register-app .reg-form {
		width: 100%;
		max-width: 28rem;
	}

	#register-app .code-field {
		align-items: stretch;
		gap: .5rem;
	}

	#register-app .code-field .control {
		margin-right: 0;
	}

	#register-app .code-field .control:first-child {
		flex: 1 1 auto;
		min-width: 0;
	}

	#register-app .code-field .control:last-child {
		flex: 0 0 auto;
	}

	#register-app .code-field .button {
		margin: 0;
		white-space: nowrap;
	}

	#register-app .tabs.is-toggle a {
		gap: .35em;
		white-space: nowrap;
	}

	@media (max-width: 480px) {
		#register-app .code-field {
			flex-wrap: wrap;
		}

		#register-app .code-field .control:first-child,
		#register-app .code-field .control:last-child {
			flex: 1 1 100%;
		}

		#register-app .tabs.is-toggle li {
			flex: 1 1 0;
			min-width: 0;
		}

		#register-app .tabs.is-toggle a {
			padding: .5em .6em;
		}
	}
</style>
<div id="register-app" v-cloak>
	<form class="box reg-form" @submit.prevent="submit">
		<h2 class="title is-5 has-text-centered">{{ i18n.title }}</h2>
		<div v-if="channels.length > 1" class="tabs is-toggle is-centered">
			<ul>
				<li v-for="item in channels" :key="item" :class="{ 'is-active': channel === item }">
					<a href="#" @click.prevent="switchChannel(item)">
						<i class="fa-solid" :class="item === 'email' ? 'fa-at' : 'fa-mobile-screen'" aria-hidden="true"></i>
						{{ item === 'email' ? i18n.email : i18n.phone }}
					</a>
				</li>
			</ul>
		</div>
		<div v-if="busy || error" class="notification" :class="busy ? 'is-info is-light' : 'is-danger is-light'">
			<button v-if="error && ! busy" class="delete" type="button" :aria-label="i18n.close" @click="error = ''"></button>
			<template v-if="busy">{{ i18n.submitting }}</template>
			<template v-else>{{ error }}</template>
		</div>

		<div class="field">
			<div class="control has-icons-left">
				<input v-if="channel === 'email'" class="input" type="email" v-model.trim="device" autocomplete="email" required :placeholder="i18n.email">
				<input v-else class="input" type="tel" v-model.trim="device" autocomplete="tel" required :placeholder="i18n.phone">
				<span class="icon is-small is-left"><i class="fa-solid" :class="channel === 'email' ? 'fa-at' : 'fa-mobile-screen'" aria-hidden="true"></i></span>
			</div>
		</div>

		<div class="field is-grouped code-field">
			<div class="control">
				<input class="input" type="text" v-model.trim="authCode" required :placeholder="i18n.code">
			</div>
			<div class="control">
				<button class="button is-outlined" type="button" :disabled="sending || countdown > 0" :class="[ `is-${wkr.color.second}`, { 'is-loading': sending } ]" @click="sendCode">
					{{ countdown > 0 ? countdown + 's' : i18n.sendCode }}
				</button>
			</div>
		</div>

		<div v-if="allowUsername" class="field">
			<input class="input" type="text" v-model.trim="userLogin" autocomplete="username" required :placeholder="i18n.username">
		</div>

		<div class="field">
			<input class="input" type="text" v-model.trim="displayName" :placeholder="i18n.name">
		</div>

		<div class="field">
			<div class="control has-icons-left has-icons-right">
				<input class="input" :type="showPassword ? 'text' : 'password'" v-model="password" autocomplete="new-password" required :placeholder="i18n.password">
				<span class="icon is-small is-left"><i class="fa-solid fa-lock" aria-hidden="true"></i></span>
				<span class="icon is-small is-right is-clickable has-text-grey" role="button" tabindex="0" :aria-label="showPassword ? i18n.hide : i18n.show"
					@click="showPassword = !showPassword" @keydown.enter.prevent="showPassword = !showPassword" @keydown.space.prevent="showPassword = !showPassword">
					<i class="fa-solid" :class="showPassword ? 'fa-eye-slash' : 'fa-eye'" aria-hidden="true"></i>
				</span>
			</div>
		</div>

		<div class="field">
			<div class="control has-icons-left has-icons-right">
				<input class="input" :type="showConfirmation ? 'text' : 'password'" v-model="passwordConfirmation" autocomplete="new-password" required :placeholder="i18n.confirmPassword">
				<span class="icon is-small is-left"><i class="fa-solid fa-lock" aria-hidden="true"></i></span>
				<span class="icon is-small is-right is-clickable has-text-grey" role="button" tabindex="0" :aria-label="showConfirmation ? i18n.hide : i18n.show"
					@click="showConfirmation = !showConfirmation" @keydown.enter.prevent="showConfirmation = !showConfirmation" @keydown.space.prevent="showConfirmation = !showConfirmation">
					<i class="fa-solid" :class="showConfirmation ? 'fa-eye-slash' : 'fa-eye'" aria-hidden="true"></i>
				</span>
			</div>
		</div>

		<div v-if="agreementUrl" class="field">
			<label class="checkbox">
				<input type="checkbox" v-model="agreement" required>
				{{ i18n.agreement }} <a :href="agreementUrl" target="_blank" rel="noopener">{{ i18n.agreementName }}</a>
			</label>
		</div>

		<div class="field">
			<button class="button is-fullwidth" type="submit" :disabled="busy" :class="[ `is-${wkr.color.primary}`, { 'is-loading': busy } ]">
				{{ i18n.submit }}
			</button>
		</div>
	</form>
</div>
<script>
	{
		const seed = typeof module_data === 'undefined' ? {} : module_data;
		const parent = document.querySelector('#register-app').parentNode;

		wkr_mount_vue('#register-app', {
			data() {
				const channels = Array.isArray( seed.channels ) && seed.channels.length ? seed.channels : ['email'];
				let channel = seed.defaultChannel || channels[0];
				if ( channels.indexOf( channel ) === -1 ) {
					channel = channels[0];
				}
				return {
					i18n: seed.i18n || {},
					channels: channels,
					channel: channel,
					allowUsername: seed.allowUsername === true,
					agreementUrl: seed.agreementUrl || '',
					agreement: false,
					interval: Number( seed.interval ) || 60,
					device: '',
					authCode: '',
					userLogin: '',
					displayName: '',
					password: '',
					passwordConfirmation: '',
					showPassword: false,
					showConfirmation: false,
					sending: false,
					countdown: 0,
					busy: false,
					error: '',
					timer: null,
				};
			},
			beforeUnmount() {
				if ( this.timer ) {
					clearInterval( this.timer );
					this.timer = null;
				}
			},
			methods: {
				stopCountdown() {
					if ( this.timer ) {
						clearInterval( this.timer );
						this.timer = null;
					}
					this.countdown = 0;
				},
				switchChannel( next ) {
					if ( this.channel === next || this.channels.indexOf( next ) === -1 ) {
						return;
					}
					this.stopCountdown();
					this.channel = next;
					this.device = '';
					this.authCode = '';
					this.error = '';
				},
				async sendCode() {
					if ( this.sending || this.countdown > 0 ) {
						return;
					}
					this.sending = true;
					this.error = '';
					try {
						await wkr_action('auth/send-code', {
							type: 'register',
							device_type: this.channel,
							device: this.device,
						});
						this.countdown = this.interval;
						this.timer = setInterval(() => {
							this.countdown -= 1;
							if ( this.countdown <= 0 ) {
								this.stopCountdown();
							}
						}, 1000 );
					} catch ( e ) {
						this.error = wkr_format_api_error( e );
					} finally {
						this.sending = false;
					}
				},
				async submit() {
					if ( this.busy ) {
						return;
					}
					this.busy = true;
					this.error = '';

					const payload = {
						device_type: this.channel,
						display_name: this.displayName,
						password: this.password,
						password_confirmation: this.passwordConfirmation,
						auth_code: this.authCode,
					};
					if ( this.channel === 'email' ) {
						payload.user_email = this.device;
					} else {
						payload.phone = this.device;
					}
					if ( this.allowUsername ) {
						payload.user_login = this.userLogin;
					}
					if ( this.agreementUrl ) {
						payload.agreement = this.agreement ? 1 : 0;
					}

					try {
						await wkr_action('auth/register', payload);
						if ( typeof wkr_reset_modal === 'function' ) {
							wkr_reset_modal();
						}
						window.dispatchEvent(new CustomEvent('wkr:logged-in'));
					} catch ( e ) {
						this.error = wkr_format_api_error( e );
						this.busy = false;
					}
				},
			},
			updated() {
				wkr_transition_height( parent, wkr_transition_time );
			},
		});
	}
</script>
