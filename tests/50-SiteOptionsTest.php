<?php
declare( strict_types=1 );

use App\Cache\Backend\CacheBackendFactory;
use App\Cache\QueryCache;
use App\Config;
use App\DB\Database;
use App\SiteOptions;

/**
 * 站点配置请求内全局数据：固定 wnd 与 WordPress 原生 option 的数据结构与默认值。
 */

test( 'SiteOptions 空配置时全部字段按固定默认值归一化', static function (): void {
	SiteOptions::assign( array() );

	assertSame( 'primary', SiteOptions::getPrimaryColor() );
	assertSame( 'primary', SiteOptions::getSecondColor() );
	assertFalse( SiteOptions::isCdnEnabled() );
	assertSame( '', SiteOptions::getCdnUrl() );
	assertSame( '', SiteOptions::getDefaultAvatarUrl() );
	assertTrue( SiteOptions::allowsEmailRegister() );
	assertTrue( SiteOptions::allowsCustomUsername() );
	assertSame( 0, SiteOptions::getAgreementPageId() );
	assertFalse( SiteOptions::isPhoneEnabled() );
	assertSame( 60, SiteOptions::getCodeInterval() );
	assertSame( '', SiteOptions::getSmsRegisterTemplate() );
	assertSame( '', SiteOptions::getSmsVerifyTemplate() );
	assertSame( '', SiteOptions::getSmsProvider() );
	assertSame( '', SiteOptions::getSmsSign() );
	assertSame( '', SiteOptions::getSmsAppId() );
	assertSame( '', SiteOptions::getMailSender() );
	assertSame( '', SiteOptions::getSecretIdFor( 'Aliyun' ) );
	assertSame( '', SiteOptions::getSecretKeyFor( 'Qcloud' ) );
	assertSame( '', SiteOptions::getSecretKeyFor( 'BaiduBce' ) );
	assertFalse( SiteOptions::isOssEnabled() );
	assertSame( '', SiteOptions::getOssProvider() );
	assertSame( '', SiteOptions::getOssEndpoint() );
	assertSame( '', SiteOptions::getOssBaseUrl() );
	assertSame( '', SiteOptions::getOssDirectory() );
	assertSame( '', SiteOptions::getOssPrivateEndpoint() );
	assertSame( '', SiteOptions::getOssPrivateBaseUrl() );
	assertSame( 600, SiteOptions::getPrivateLinkExpires() );
	assertSame( array(), SiteOptions::getDirectUploadBuckets() );
	assertFalse( SiteOptions::isRegistrationEnabled() );
	assertSame( 'Site', SiteOptions::getSiteName() );
	assertSame( '', SiteOptions::getDefaultRole() );
	assertSame( '+00:00', SiteOptions::getTimezoneString() );
} );

test( 'SiteOptions 按 WordPress 时区选项归一化，非法时区回落 gmt_offset', static function (): void {
	SiteOptions::assign( array(), array( 'timezone_string' => 'Asia/Shanghai', 'gmt_offset' => 0 ) );
	assertSame( 'Asia/Shanghai', SiteOptions::getTimezoneString() );

	SiteOptions::assign( array(), array( 'timezone_string' => '', 'gmt_offset' => '5.5' ) );
	assertSame( '+05:30', SiteOptions::getTimezoneString() );

	SiteOptions::assign( array(), array( 'timezone_string' => '', 'gmt_offset' => '-3.75' ) );
	assertSame( '-03:45', SiteOptions::getTimezoneString() );

	// 分钟取整应进位到小时，避免生成 +05:60 这类非法偏移。
	SiteOptions::assign( array(), array( 'timezone_string' => '', 'gmt_offset' => '5.999' ) );
	assertSame( '+06:00', SiteOptions::getTimezoneString() );

	SiteOptions::assign( array(), array( 'timezone_string' => 'Invalid/Zone', 'gmt_offset' => 8 ) );
	assertSame( '+08:00', SiteOptions::getTimezoneString() );
} );

test( 'SiteOptions 按 wnd 原始键解析类型、开关、URL 与 bucket 列表', static function (): void {
	SiteOptions::assign( array(
		'primary_color'             => ' Danger ',
		'second_color'              => 'Warning',
		'enable_cdn'                => 1,
		'cdn_url'                   => ' https://cdn.example.com// ',
		'default_avatar_url'        => ' https://example.com/a.jpg ',
		'disable_email_reg'         => '1',
		'disable_user_login'        => '0',
		'agreement'                 => '12',
		'enable_sms'                => 1,
		'min_verification_interval' => '120',
		'sms_template_r'            => ' SMS_REG ',
		'sms_template_v'            => 'SMS_VERIFY',
		'sms_sp'                    => 'Qcloud',
		'sms_sign'                  => ' MYSIGN ',
		'sms_appid'                 => '1400000001',
		'aliyun_dm_account'         => ' noreply@example.com ',
		'enable_oss'                => 1,
		'oss_endpoint'              => 'https://oss.example.com/',
		'oss_base_url'              => ' https://cdn.example.com// ',
		'oss_dir'                   => '/site/assets/',
		'oss_endpoint_private'      => 'https://private.example.com/',
		'oss_base_url_private'      => 'https://private-cdn.example.com/',
		'oss_sign_expires'          => '0',
		'oss_direct_bucket'         => ' Direct-Bucket, , other-bucket ',
	) );

	assertSame( 'danger', SiteOptions::getPrimaryColor() );
	assertSame( 'warning', SiteOptions::getSecondColor() );
	assertTrue( SiteOptions::isCdnEnabled() );
	assertSame( 'https://cdn.example.com', SiteOptions::getCdnUrl() );
	assertSame( 'https://example.com/a.jpg', SiteOptions::getDefaultAvatarUrl() );
	assertFalse( SiteOptions::allowsEmailRegister() );
	assertTrue( SiteOptions::allowsCustomUsername() );
	assertSame( 12, SiteOptions::getAgreementPageId() );
	assertTrue( SiteOptions::isPhoneEnabled() );
	assertSame( 120, SiteOptions::getCodeInterval() );
	assertSame( 'SMS_REG', SiteOptions::getSmsRegisterTemplate() );
	assertSame( 'SMS_VERIFY', SiteOptions::getSmsVerifyTemplate() );
	assertSame( 'Qcloud', SiteOptions::getSmsProvider() );
	assertSame( 'MYSIGN', SiteOptions::getSmsSign() );
	assertSame( '1400000001', SiteOptions::getSmsAppId() );
	assertSame( 'noreply@example.com', SiteOptions::getMailSender() );
	assertTrue( SiteOptions::isOssEnabled() );
	assertSame( 'https://oss.example.com', SiteOptions::getOssEndpoint() );
	assertSame( 'https://cdn.example.com', SiteOptions::getOssBaseUrl() );
	assertSame( 'site/assets', SiteOptions::getOssDirectory() );
	assertSame( 'https://private.example.com', SiteOptions::getOssPrivateEndpoint() );
	assertSame( 'https://private-cdn.example.com', SiteOptions::getOssPrivateBaseUrl() );
	assertSame( 60, SiteOptions::getPrivateLinkExpires() );
	assertSame( array( 'direct-bucket', 'other-bucket' ), SiteOptions::getDirectUploadBuckets() );
} );

test( 'SiteOptions 按服务商选择密钥，未知服务商回落阿里云', static function (): void {
	SiteOptions::assign( array(
		'aliyun_secretid'   => 'aliyun-id',
		'aliyun_secretkey'  => 'aliyun-key',
		'tencent_secretid'  => 'tencent-id',
		'tencent_secretkey' => 'tencent-key',
		'baidu_secretid'    => 'baidu-id',
		'baidu_secretkey'   => 'baidu-key',
	) );

	assertSame( 'aliyun-id', SiteOptions::getSecretIdFor( 'Aliyun' ) );
	assertSame( 'aliyun-key', SiteOptions::getSecretKeyFor( 'AliyunROA' ) );
	assertSame( 'tencent-id', SiteOptions::getSecretIdFor( 'Qcloud' ) );
	assertSame( 'tencent-key', SiteOptions::getSecretKeyFor( 'Qcloud' ) );
	assertSame( 'baidu-id', SiteOptions::getSecretIdFor( 'BaiduBce' ) );
	assertSame( 'baidu-key', SiteOptions::getSecretKeyFor( 'BaiduBce' ) );
	assertSame( 'aliyun-id', SiteOptions::getSecretIdFor( 'Unknown' ) );
	assertSame( 'aliyun-key', SiteOptions::getSecretKeyFor( 'Unknown' ) );
} );

test( 'SiteOptions 配色仅接受 Bulma 色名，空值或非法值回落 primary', static function (): void {
	SiteOptions::assign( array( 'primary_color' => '', 'second_color' => 'is-danger" onclick="alert(1)' ) );

	assertSame( 'primary', SiteOptions::getPrimaryColor() );
	assertSame( 'primary', SiteOptions::getSecondColor() );
} );

test( 'SiteOptions CDN 节点仅接受 http/https', static function (): void {
	SiteOptions::assign( array(
		'enable_cdn' => 1,
		'cdn_url'    => 'javascript:alert(1)',
	) );

	assertSame( '', SiteOptions::getCdnUrl() );
} );

test( 'SiteOptions reset 复位到固定默认值', static function (): void {
	$values = fixtureConfig();
	$values['db']['type'] = 'sqlite';
	$values['db']['database'] = ':memory:';
	$database = new Database( Config::fromArray( $values ) );
	$GLOBALS['wpdb'] = $database->wpdb();
	$database->connection()->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );

	SiteOptions::assign( array( 'default_avatar_url' => 'https://example.com/a.jpg' ), array( 'blogname' => 'Radio Hub' ) );
	SiteOptions::reset();

	assertSame( '', SiteOptions::getDefaultAvatarUrl() );
	assertSame( 'Site', SiteOptions::getSiteName() );
} );

test( 'SiteOptions loadPersistent 一次批量查询并跨请求命中持久缓存，写 options 后按代际失效', static function (): void {
	$fixture  = optionFunctionsFixture();
	$database = $fixture[1];
	$medoo    = $fixture[2]->medoo();
	SiteOptions::reset();
	CacheBackendFactory::setBackend( new RecordingCacheBackend() );

	try {
		$medoo->insert( 'options', array( 'option_name' => 'wnd', 'option_value' => serialize( array( 'default_avatar_url' => 'https://example.com/a.jpg' ) ), 'autoload' => 'yes' ) );
		$medoo->insert( 'options', array( 'option_name' => 'blogname', 'option_value' => 'Radio Hub', 'autoload' => 'yes' ) );
		$medoo->insert( 'options', array( 'option_name' => 'users_can_register', 'option_value' => '1', 'autoload' => 'yes' ) );
		$medoo->insert( 'options', array( 'option_name' => 'default_role', 'option_value' => 'editor', 'autoload' => 'yes' ) );
		$medoo->insert( 'options', array( 'option_name' => 'timezone_string', 'option_value' => 'Asia/Shanghai', 'autoload' => 'yes' ) );
		$medoo->insert( 'options', array( 'option_name' => 'lazy_option', 'option_value' => 'deferred', 'autoload' => 'no' ) );
		$database->resetLog();

		SiteOptions::loadPersistent();
		assertSame( 1, $database->queryCount() );
		assertSame( 'https://example.com/a.jpg', SiteOptions::getDefaultAvatarUrl() );
		assertSame( 'Radio Hub', SiteOptions::getSiteName() );
		assertTrue( SiteOptions::isRegistrationEnabled() );
		assertSame( 'editor', SiteOptions::getDefaultRole() );
		assertSame( 'Asia/Shanghai', SiteOptions::getTimezoneString() );

		// 同请求重复调用只执行一次批量查询。
		SiteOptions::loadPersistent();
		assertSame( 1, $database->queryCount() );

		// 模拟下一请求：持久缓存命中，0 条 SQL。
		resetCacheState();
		SiteOptions::reset();
		$database->resetLog();
		SiteOptions::loadPersistent();
		assertSame( 0, $database->queryCount() );
		assertSame( 'Radio Hub', SiteOptions::getSiteName() );
		assertSame( array( 'query_cache' => 'none' ), QueryCache::meta() );

		// options 表写后递增代际，下一请求重新批量查询并读到新值。
		update_option( 'blogname', 'New Hub' );
		resetCacheState();
		SiteOptions::reset();
		$database->resetLog();
		SiteOptions::loadPersistent();
		assertSame( 1, $database->queryCount() );
		assertSame( 'New Hub', SiteOptions::getSiteName() );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'SiteOptions loadRowCache 一次批量查询，跨请求命中 Row 多行结果缓存，写 options 后按代际失效', static function (): void {
	$fixture  = optionFunctionsFixture();
	$database = $fixture[1];
	$medoo    = $fixture[2]->medoo();
	SiteOptions::reset();
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$medoo->insert( 'options', array( 'option_name' => 'wnd', 'option_value' => serialize( array( 'default_avatar_url' => 'https://example.com/a.jpg' ) ), 'autoload' => 'yes' ) );
		$medoo->insert( 'options', array( 'option_name' => 'blogname', 'option_value' => 'Radio Hub', 'autoload' => 'yes' ) );
		$database->resetLog();

		SiteOptions::loadRowCache();
		assertSame( 1, $database->queryCount() );
		assertSame( 'https://example.com/a.jpg', SiteOptions::getDefaultAvatarUrl() );
		assertSame( 'Radio Hub', SiteOptions::getSiteName() );

		SiteOptions::loadRowCache();
		assertSame( 1, $database->queryCount() );

		// 模拟下一请求：命中 Options::select 的多行结果缓存，0 条 SQL。
		resetCacheState();
		SiteOptions::reset();
		$database->resetLog();
		SiteOptions::loadRowCache();
		assertSame( 0, $database->queryCount() );
		assertSame( 'Radio Hub', SiteOptions::getSiteName() );

		// options 表写后递增代际，下一请求重新批量查询并读到新值。
		update_option( 'blogname', 'New Hub' );
		resetCacheState();
		SiteOptions::reset();
		$database->resetLog();
		assertSame( 'New Hub', SiteOptions::getSiteName() );
		assertSame( 1, $database->queryCount() );
		assertNotSame( array(), $backend->values );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '首次读取配置方法时自动批量加载，外部无需主动触发', static function (): void {
	$fixture  = optionFunctionsFixture();
	$database = $fixture[1];
	$medoo    = $fixture[2]->medoo();
	$medoo->insert( 'options', array( 'option_name' => 'wnd', 'option_value' => serialize( array( 'default_avatar_url' => 'https://example.com/a.jpg' ) ), 'autoload' => 'yes' ) );
	$medoo->insert( 'options', array( 'option_name' => 'blogname', 'option_value' => 'Radio Hub', 'autoload' => 'yes' ) );
	SiteOptions::reset();
	resetCacheState();
	$database->resetLog();

	assertSame( 'Radio Hub', SiteOptions::getSiteName() );
	assertSame( 1, $database->queryCount() );

	assertSame( 'https://example.com/a.jpg', SiteOptions::getDefaultAvatarUrl() );
	assertSame( '', SiteOptions::getSecretIdFor( 'Aliyun' ) );
	assertSame( 1, $database->queryCount() );
} );

test( 'Application 默认不加载站点配置', static function (): void {
	$source  = file_get_contents( dirname( __DIR__ ) . '/src/Application.php' );
	$wpdbPos = strpos( $source, "\$GLOBALS['wpdb'] = \$database->wpdb();" );

	assertTrue( $wpdbPos !== false );
	assertTrue( strpos( $source, 'SiteOptions::' ) === false );
} );
