<style>
	#reset-password-app {
		display: flex;
		justify-content: center;
		padding: 0;
	}

	#reset-password-app .reset-form {
		width: 100%;
		max-width: 28rem;
	}

	#reset-password-app .code-field {
		align-items: stretch;
		gap: .5rem;
	}

	#reset-password-app .code-field .control {
		margin-right: 0;
	}

	#reset-password-app .code-field .control:first-child {
		flex: 1 1 auto;
		min-width: 0;
	}

	#reset-password-app .code-field .control:last-child {
		flex: 0 0 auto;
	}

	#reset-password-app .code-field .button {
		margin: 0;
		white-space: nowrap;
	}

	#reset-password-app .tabs.is-toggle a {
		gap: .35em;
		white-space: nowrap;
	}

	@media (max-width: 480px) {
		#reset-password-app .code-field {
			flex-wrap: wrap;
		}

		#reset-password-app .code-field .control:first-child,
		#reset-password-app .code-field .control:last-child {
			flex: 1 1 100%;
		}

		#reset-password-app .tabs.is-toggle li {
			flex: 1 1 0;
			min-width: 0;
		}

		#reset-password-app .tabs.is-toggle a {
			padding: .5em .6em;
		}

		#reset-password-app .field.is-grouped {
			flex-wrap: wrap;
			justify-content: center;
		}
	}
</style>
<div id="reset-password-app" v-cloak>
	<form v-if="! done" class="box reset-form" @submit.prevent="submit">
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
				<input v-if="channel === 'email'" class="input" type="email" v-model.trim="device" :readonly="readonly" autocomplete="email" required :placeholder="i18n.email">
				<input v-else class="input" type="tel" v-model.trim="device" :readonly="readonly" autocomplete="tel" required :placeholder="i18n.phone">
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

		<div class="field">
			<div class="control has-icons-left has-icons-right">
				<input class="input" :type="showPassword ? 'text' : 'password'" v-model="password" autocomplete="new-password" required :placeholder="i18n.newPassword">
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

		<div class="field">
			<button class="button is-fullwidth" type="submit" :disabled="busy" :class="[ `is-${wkr.color.primary}`, { 'is-loading': busy } ]">
				{{ i18n.submit }}
			</button>
		</div>
	</form>

	<div v-else class="box has-text-centered">
		<p class="mb-4">{{ i18n.success }}</p>
		<div class="field is-grouped is-grouped-centered">
			<div v-if="! readonly" class="control">
				<button class="button" type="button" :class="`is-${wkr.color.primary}`" @click="openLogin">{{ i18n.logIn }}</button>
			</div>
			<div class="control">
				<button class="button" type="button" @click="close">{{ i18n.close }}</button>
			</div>
		</div>
	</div>
</div>
<script>
	{
		const seed = typeof module_data === 'undefined' ? {} : module_data;
		const parent = document.querySelector('#reset-password-app').parentNode;

		wkr_mount_vue('#reset-password-app', {
			data() {
				const channels = Array.isArray( seed.channels ) && seed.channels.length ? seed.channels : ['email'];
				let channel = seed.defaultChannel || channels[0];
				if ( channels.indexOf( channel ) === -1 ) {
					channel = channels[0];
				}
				const boundDevices = seed.boundDevices || {};
				return {
					i18n: seed.i18n || {},
					channels: channels,
					channel: channel,
					boundDevices: boundDevices,
					interval: Number( seed.interval ) || 60,
					device: boundDevices[channel] || '',
					readonly: !! boundDevices[channel],
					authCode: '',
					password: '',
					passwordConfirmation: '',
					showPassword: false,
					showConfirmation: false,
					sending: false,
					countdown: 0,
					busy: false,
					done: false,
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
					this.device = this.boundDevices[next] || '';
					this.readonly = !! this.boundDevices[next];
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
							type: 'reset_password',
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

					try {
						await wkr_action('auth/reset-password', {
							device_type: this.channel,
							device: this.device,
							auth_code: this.authCode,
							password: this.password,
							password_confirmation: this.passwordConfirmation,
						});
						this.done = true;
					} catch ( e ) {
						this.error = wkr_format_api_error( e );
					} finally {
						this.busy = false;
					}
				},
				openLogin() {
					wkr_ajax_modal('login');
				},
				close() {
					wkr_reset_modal();
				},
			},
			updated() {
				wkr_transition_height( parent, wkr_transition_time );
			},
		});
	}
</script>
