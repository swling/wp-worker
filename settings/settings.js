/*
 * 系统设置页公共逻辑：按分组装载默认值并挂载表单，统一从 option 接口读写。
 * 这里不做字段声明或界面生成；新增分组直接改 settings/index.php、这里的表和一份 view.php。
 */
( function () {
	'use strict';

	const config = typeof settings_data !== 'undefined' ? settings_data : {};
	const optionName = String( config.optionName || 'wnd' );
	const group = String( config.group || 'general' );

	// 会话在设置页过期时（公共层 401 广播）跳回面板登录，而非让用户困在报错的表单页。
	window.addEventListener( 'wkr:unauthorized', function () {
		window.location.assign( String( config.dashboardPath || '/dashboard' ) );
	} );

	// 每组的键就是写入 option 的字段，值与表单控件一一对应。
	const formDefaults = {
		general: {
			front_page: '',
			agreement: '',
			default_avatar_url: '',
			max_upload_size: '',
			max_stick_posts: '',
			primary_color: 'primary',
			second_color: 'primary',
			disable_locale: '',
			enable_multi_language: 1,
			enable_admin_optimization: 1,
			disable_rest_nonce: '',
			enable_error_log: 1,
		},
		accesskey: {
			tencent_secretid: '',
			tencent_secretkey: '',
			aliyun_secretid: '',
			aliyun_secretkey: '',
			baidu_secretid: '',
			baidu_secretkey: '',
		},
		transaction: {
			commission_rate: '',
			enable_anon_order: '',
		},
		payment: {
			payment_sandbox: '',
			alipay_qrcode: '',
			alipay_appid: '',
			alipay_root_cert_sn: '',
			alipay_app_cert_sn: '',
			alipay_app_private_key: '',
			alipay_public_key: '',
			wechat_mchid: '',
			wechat_appid: '',
			wechat_apikey: '',
			wechat_apicert_sn: '',
			wechat_private_key: '',
			paypal_clientid: '',
			paypal_secret: '',
		},
		sms: {
			disable_email_reg: '',
			disable_user_login: '',
			enable_sms: '',
			sms_sp: 'Qcloud',
			min_verification_interval: '',
			sms_appid: '',
			sms_sign: '',
			sms_template_r: '',
			sms_template_v: '',
		},
		captcha: {
			captcha_service: '',
			captcha_appid: '',
			captcha_appkey: '',
		},
		social_login: {
			qq_appid: '',
			qq_appkey: '',
			google_appid: '',
			google_appkey: '',
		},
		oss: {
			enable_oss: '',
			oss_local_storage: '',
			oss_sp: 'Qcloud',
			oss_endpoint: '',
			oss_dir: '',
			oss_base_url: '',
			oss_endpoint_private: '',
			oss_base_url_private: '',
			oss_sign_expires: '',
			oss_direct_bucket: '',
		},
		cdn: {
			enable_cdn: '',
			cdn_url: '',
			cdn_dir: '',
			cdn_excludes: '',
		},
		app: {
			wechat_app: '',
		},
		email: {
			aliyun_dm_account: '',
		},
		affiliate: {
			reg_commission: '',
			reg_bonus: '',
		},
		optimize: {
			convert_webp: 1,
			webp_quality: '',
		},
	};

	// 公共层封装 wkr_query / wkr_action 是 throw 模型：成功返回 data、失败抛出带 status/code 的错误。
	// 所以 option_not_found 直接在 catch 里判 error.code，无需额外解包层。
	async function loadOption() {
		try {
			const data = await wkr_query( 'option', { name: optionName } );

			return { value: data && typeof data.value === 'object' && data.value !== null ? data.value : {}, exists: true };
		} catch ( error ) {
			if ( error.code === 'option_not_found' ) {
				return { value: {}, exists: false };
			}

			throw error;
		}
	}

	function createForm( defaults ) {
		// wnd 的配置是扁平的 option 数组，一组只读写自己声明的键，不动其他组的键。
		const fieldNames = Object.keys( defaults );

		return {
			data() {
				return {
					form: Object.assign( {}, defaults ),
					optionExists: false,
					loading: true,
					saving: false,
					message: '',
					error: '',
				};
			},
			async mounted() {
				try {
					const option = await loadOption();

					this.optionExists = option.exists;
					fieldNames.forEach( ( fieldName ) => {
						if ( Object.prototype.hasOwnProperty.call( option.value, fieldName ) ) {
							this.form[ fieldName ] = option.value[ fieldName ];
						}
					} );
				} catch ( error ) {
					this.error = error.message;
				} finally {
					this.loading = false;
				}
			},
			methods: {
				async save() {
					this.saving = true;
					this.message = '';
					this.error = '';

					try {
						const option = await loadOption();
						const value  = Object.assign( {}, option.value );
						const action = option.exists ? 'option/update' : 'option/insert';

						fieldNames.forEach( ( fieldName ) => {
							value[ fieldName ] = this.form[ fieldName ];
						} );

						// 经 wkr_action 封装（自动拼 /api/action 基址、JSON 体承载嵌套 option 分区）；
						// throw 模型：失败抛出带 status/code 的错误，由下面 catch 取 error.message 显示。
						await wkr_action( action, {
							option: { name: optionName, value: value, autoload: 'yes' },
						} );

						this.optionExists = true;
						this.message = String( config.savedText || 'Saved' );
					} catch ( error ) {
						this.error = error.message;
					} finally {
						this.saving = false;
					}
				},
			},
		};
	}

	function bindTopbar() {
		const localeSelect = document.getElementById( 'settings-locale' );
		const logoutButton = document.getElementById( 'settings-logout' );

		localeSelect.addEventListener( 'change', function () {
			const localeValue = localeSelect.value;

			if ( ! localeValue || localeValue === config.locale ) {
				return;
			}

			const maxAge = 3600 * 24 * 365;

			document.cookie = 'wkr_lang=' + encodeURIComponent( localeValue ) + '; path=/; max-age=' + maxAge + '; samesite=Lax';

			const url = new URL( window.location.href );

			url.searchParams.set( 'lang', localeValue );
			window.location.assign( url.href );
		} );

		logoutButton.addEventListener( 'click', async function () {
			await wkr_logout();
			window.location.reload();
		} );
	}

	bindTopbar();
	Vue.createApp( createForm( formDefaults[ group ] || {} ) ).mount( '#settings-form' );
} )();
