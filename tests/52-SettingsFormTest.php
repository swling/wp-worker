<?php
declare( strict_types=1 );

use App\Auth\Auth;
use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\DB\RequestRowCache;
use App\Frontend\PageRouter;
use App\SiteOptions;

/**
 * 设置表单生成器回归：字段声明完整性、选项回填类型对齐与分组写入不互相覆盖。
 */

/**
 * 渲染指定分组的设置页并取出表单结构。
 *
 * @param string $group 设置分组键
 * @param array<string, mixed> $config 注入的配置值
 * @return array<string, mixed> 表单结构数组
 */
function settingsFormStructure( string $group, array $config = array() ): array {
	$query = array( 'group' => $group );
	if ( isset( $_GET['lang'] ) && is_scalar( $_GET['lang'] ) ) {
		$query['lang'] = (string) $_GET['lang'];
	}

	$params = array( 'query' => $query );
	if ( $config !== array() ) {
		$params['sql'] = array(
			'CREATE TABLE IF NOT EXISTS wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )',
		);
		$params['rows'] = array(
			'options' => array(
				array(
					'option_name'  => 'wnd',
					'option_value' => serialize( $config ),
					'autoload'     => 'yes',
				),
			),
		);
	}

	$body = responseBody( frontendResponse( PageRouter::SETTINGS_PATH, 'default', $params ) );
	preg_match( '/const settings_data = (\{.*\});/s', $body, $matches );

	return json_decode( $matches[1], true )['form'];
}

/**
 * 建带管理员与 wnd 配置行的内存库，供 update-config 动作测试。
 *
 * @return Database 已装配的数据库连接
 */
function settingsActionFixture(): Database {
	$values                   = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );
	RequestRowCache::reset();
	resetCacheState();
	SiteOptions::reset();

	$database = new Database( $config );
	$medoo    = $database->connection();
	$GLOBALS['wpdb'] = $database->wpdb();

	$medoo->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY, user_login TEXT, user_pass TEXT DEFAULT "", user_email TEXT DEFAULT "" )' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->insert( 'users', array( 'ID' => 7, 'user_login' => 'admin' ) );
	$medoo->insert(
		'usermeta',
		array(
			'user_id'    => 7,
			'meta_key'   => 'wp_capabilities',
			'meta_value' => serialize( array( 'administrator' => true ) ),
		)
	);
	$medoo->insert(
		'options',
		array(
			'option_name'  => 'wnd',
			'option_value' => serialize( array(
				'front_page'        => 12,
				'aliyun_dm_account' => 'sender@example.com',
			) ),
			'autoload'     => 'yes',
		)
	);

	return $database;
}

test( '设置表单 13 组声明覆盖全部配置键，控件类型均已注册', function (): void {
	$groups = array(
		'general', 'accesskey', 'transaction', 'payment', 'sms', 'captcha',
		'social_login', 'oss', 'cdn', 'app', 'email', 'affiliate', 'optimize',
	);
	$expected = array(
		'front_page', 'agreement', 'default_avatar_url', 'max_upload_size', 'max_stick_posts',
		'primary_color', 'second_color', 'disable_locale', 'enable_multi_language',
		'enable_admin_optimization', 'disable_rest_nonce', 'enable_error_log',
		'tencent_secretid', 'tencent_secretkey', 'aliyun_secretid', 'aliyun_secretkey',
		'baidu_secretid', 'baidu_secretkey',
		'commission_rate', 'enable_anon_order',
		'payment_sandbox', 'alipay_qrcode', 'alipay_appid', 'alipay_root_cert_sn',
		'alipay_app_cert_sn', 'alipay_app_private_key', 'alipay_public_key', 'wechat_mchid',
		'wechat_appid', 'wechat_apikey', 'wechat_apicert_sn', 'wechat_private_key',
		'paypal_clientid', 'paypal_secret',
		'disable_email_reg', 'disable_user_login', 'enable_sms', 'sms_sp',
		'min_verification_interval', 'sms_appid', 'sms_sign', 'sms_template_r', 'sms_template_v',
		'captcha_service', 'captcha_appid', 'captcha_appkey',
		'qq_appid', 'qq_appkey', 'google_appid', 'google_appkey',
		'enable_oss', 'oss_local_storage', 'oss_sp', 'oss_endpoint', 'oss_dir',
		'oss_base_url', 'oss_endpoint_private', 'oss_base_url_private',
		'oss_sign_expires', 'oss_direct_bucket',
		'enable_cdn', 'cdn_url', 'wechat_app', 'aliyun_dm_account',
		'reg_commission', 'reg_bonus', 'convert_webp', 'webp_quality',
	);
	$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/form-builder.js' );

	$declared = array();
	foreach ( $groups as $group ) {
		$structure = settingsFormStructure( $group );
		assertSame( 'admin/update-config', $structure['action'] );
		assertSame( 'config', $structure['payload_root'] );
		assertSame( '12rem', $structure['label_width'] );

		foreach ( $structure['fields'] as $field ) {
			$declared[] = $field['name'];
			assertTrue( preg_match( '/^\s*' . preg_quote( $field['type'], '/' ) . ':\s*\{/m', $js ) === 1, '未注册控件：' . $field['type'] );
			if ( $field['type'] === 'radio' || $field['type'] === 'select' ) {
				assertTrue( ! empty( $field['props']['options'] ), '选项为空：' . $field['name'] );
			}
		}
	}

	sort( $declared );
	sort( $expected );
	assertSame( $expected, $declared );
} );

test( '配置回填按选项声明对齐单选与下拉的值类型', function (): void {
	$config = array(
		'enable_oss'    => '1',
		'oss_sp'        => 'Qcloud',
		'convert_webp'  => '-1',
		'primary_color' => 'danger',
		'cdn_url'       => 'https://cdn.example.com',
	);
	$byName = array();
	foreach ( array( 'general', 'oss', 'optimize', 'cdn' ) as $group ) {
		foreach ( settingsFormStructure( $group, $config )['fields'] as $field ) {
			$byName[ $field['name'] ] = $field['value'];
		}
	}

	assertSame( 1, $byName['enable_oss'] );
	assertSame( 'Qcloud', $byName['oss_sp'] );
	assertSame( -1, $byName['convert_webp'] );
	assertSame( 'danger', $byName['primary_color'] );
	assertSame( 'https://cdn.example.com', $byName['cdn_url'] );
	assertSame( '', $byName['front_page'] );
} );

test( 'update-config 只覆盖本组提交的键，其他分组配置保持不变', function (): void {
	$database = settingsActionFixture();
	$response = postAction( $database, '/api/action/admin/update-config', 7, array( 'config' => array( 'front_page' => 20 ) ) );

	assertSame( 200, $response['status'] );
	assertSame( array( 'front_page' => 20 ), $response['data']['config'] );

	$config = wkr_get_config();
	assertSame( 20, $config['front_page'] );
	assertSame( 'sender@example.com', $config['aliyun_dm_account'] );
} );

test( 'update-config 统一去除字符串首尾空白，保留非字符串值', function (): void {
	$database = settingsActionFixture();
	$response = postAction( $database, '/api/action/admin/update-config', 7, array( 'config' => array(
		'default_avatar_url' => "  https://example.com/a.png \t\n",
		'front_page'         => 12,
	) ) );

	assertSame( 200, $response['status'] );
	assertSame( 'https://example.com/a.png', $response['data']['config']['default_avatar_url'] );
	assertSame( 12, wkr_get_config()['front_page'] );
	assertSame( 'https://example.com/a.png', wkr_get_config()['default_avatar_url'] );
} );

test( '仅设置菜单随语言切换，表单文案按场景直写不翻译', function (): void {
	$groups = array( 'general', 'accesskey', 'transaction', 'payment', 'sms', 'captcha',
		'social_login', 'oss', 'cdn', 'app', 'email', 'affiliate', 'optimize' );
	$get    = $_GET;
	try {
		$_GET = array( 'lang' => 'en_US' );
		wkr_locale_reset();
		$enStructures = array();
		foreach ( $groups as $group ) {
			$enStructures[ $group ] = settingsFormStructure( $group );
		}
		assertSame( 'General', __( 'General', 'wkr' ) );
		assertSame( 'Storage', __( 'Storage', 'wkr' ) );

		$_GET = array( 'lang' => 'zh_CN' );
		wkr_locale_reset();
		assertSame( '常规', __( 'General', 'wkr' ) );
		assertSame( '对象存储', __( 'Storage', 'wkr' ) );

		foreach ( $groups as $group ) {
			assertSame( $enStructures[ $group ]['fields'], settingsFormStructure( $group )['fields'], '表单字段文案不应随语言切换：' . $group );
		}
		assertSame( 'Save', $enStructures['general']['submit']['text'] );
		assertSame( '保存', settingsFormStructure( 'general' )['submit']['text'] );
		assertSame( '前端页面', $enStructures['general']['fields'][0]['label'] );
		assertSame( '页面 ID', $enStructures['general']['fields'][0]['props']['placeholder'] );
		assertSame( 'Rest Nonce', $enStructures['general']['fields'][10]['label'] );

		foreach ( glob( dirname( __DIR__ ) . '/settings/forms/*.php' ) as $file ) {
			assertFalse( str_contains( (string) file_get_contents( $file ), "__(" ), '表单声明不应调用翻译函数：' . $file );
		}
	} finally {
		$_GET = $get;
		wkr_locale_reset();
	}
} );
