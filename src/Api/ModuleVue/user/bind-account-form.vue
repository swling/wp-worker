<style>
	#bind-account-app {
		display: flex;
		justify-content: center;
		padding: 0;
	}

	#bind-account-app .bind-form {
		width: 100%;
		max-width: 28rem;
	}

	#bind-account-app .code-field {
		align-items: stretch;
		gap: .5rem;
	}

	#bind-account-app .code-field .control {
		margin-right: 0;
	}

	#bind-account-app .code-field .control:first-child {
		flex: 1 1 auto;
		min-width: 0;
	}

	#bind-account-app .code-field .control:last-child {
		flex: 0 0 auto;
	}

	#bind-account-app .code-field .button {
		margin: 0;
		white-space: nowrap;
	}

	#bind-account-app .tabs.is-toggle a {
		gap: .35em;
		white-space: nowrap;
	}

	@media (max-width: 480px) {
		#bind-account-app .code-field {
			flex-wrap: wrap;
		}

		#bind-account-app .code-field .control:first-child,
		#bind-account-app .code-field .control:last-child {
			flex: 1 1 100%;
		}

		#bind-account-app .tabs.is-toggle li {
			flex: 1 1 0;
			min-width: 0;
		}

		#bind-account-app .tabs.is-toggle a {
			padding: .5em .6em;
		}
	}
</style>
<div id="bind-account-app" v-cloak>
	<form class="box bind-form" @submit.prevent="submit">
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
		<div v-if="busy || error || success" class="notification" :class="success ? 'is-success is-light' : (busy ? 'is-info is-light' : 'is-danger is-light')">
			<button v-if="error && ! busy" class="delete" type="button" :aria-label="i18n.close" @click="error = ''"></button>
			<template v-if="busy">{{ i18n.submitting }}</template>
			<template v-else-if="success">{{ i18n.success }}</template>
			<template v-else>{{ error }}</template>
		</div>

		<div class="field">
			<input class="input" type="text" :value="boundDevice" :placeholder="i18n.none" :aria-label="i18n.current" readonly>
		</div>

		<div v-if="needPassword" class="field">
			<div class="control has-icons-left has-icons-right">
				<input class="input" :type="showPassword ? 'text' : 'password'" v-model="password" autocomplete="current-password" required :placeholder="i18n.currentPassword">
				<span class="icon is-small is-left"><i class="fa-solid fa-lock" aria-hidden="true"></i></span>
				<span class="icon is-small is-right is-clickable has-text-grey" role="button" tabindex="0" :aria-label="showPassword ? i18n.hide : i18n.show"
					@click="showPassword = !showPassword" @keydown.enter.prevent="showPassword = !showPassword" @keydown.space.prevent="showPassword = !showPassword">
					<i class="fa-solid" :class="showPassword ? 'fa-eye-slash' : 'fa-eye'" aria-hidden="true"></i>
				</span>
			</div>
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
		const parent = document.querySelector('#bind-account-app').parentNode;

		wkr_mount_vue('#bind-account-app', {
			data() {
				const channels = Array.isArray( seed.channels ) && seed.channels.length ? seed.channels : ['email'];
				const boundDevices = seed.boundDevices || {};
				let channel = seed.defaultChannel || channels[0];
				if ( channels.indexOf( channel ) === -1 ) {
					channel = channels[0];
				}
				const boundDevice = boundDevices[channel] || '';
				return {
					i18n: seed.i18n || {},
					channels: channels,
					channel: channel,
					boundDevices: boundDevices,
					boundDevice: boundDevice,
					needPassword: boundDevice !== '',
					interval: Number( seed.interval ) || 60,
					device: '',
					authCode: '',
					password: '',
					showPassword: false,
					sending: false,
					countdown: 0,
					busy: false,
					success: false,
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
					this.boundDevice = this.boundDevices[next] || '';
					this.needPassword = this.boundDevice !== '';
					this.device = '';
					this.authCode = '';
					this.password = '';
					this.success = false;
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
							type: 'bind',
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
					this.success = false;

					const payload = {
						device_type: this.channel,
						device: this.device,
						auth_code: this.authCode,
					};
					if ( this.needPassword ) {
						payload.password = this.password;
					}

					try {
						const result = await wkr_action('auth/bind-account', payload);
						this.success = true;
						this.boundDevice = this.device;
						this.boundDevices[this.channel] = this.device;
						this.needPassword = true;
						this.device = '';
						this.authCode = '';
						this.password = '';
						this.stopCountdown();
					} catch ( e ) {
						this.error = wkr_format_api_error( e );
					} finally {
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
