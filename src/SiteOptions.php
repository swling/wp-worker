<?php
declare( strict_types=1 );

namespace App;

use App\Cache\QueryCache;
use App\DB\Table\Options;
use DateTimeZone;
use Exception;
use function maybe_unserialize;

/**
 * 站点配置：把 wnd 配置与常用 WordPress 原生 option 归一化为固定结构。
 *
 * 所有 option 键名、类型转换与默认值集中在本类，外部只调用语义化的具名读取方法，
 * 不感知存储键，也不需要主动触发加载：首次读取时自动执行一次批量查询并归一化。
 * 方法名按业务语义定义，与插件 option 键解耦，后期调整存储结构不影响调用方。
 * 数据由 RequestState::reset() 按请求复位，worker 常驻不串请求。
 * 默认走 Options::select() 的多行结果缓存（loadRowCache()），loadPersistent() 为 QueryCache 对照口径。
 * 设置页继续通过 wkr_get_config() / wkr_update_config() 透传原始 wnd 数组，
 * 本类只约束业务侧读取；底层 option 兼容层不依赖本类。
 */
final class SiteOptions {
	/** @var int 私有链接最小有效期（秒） */
	private const MIN_OSS_SIGN_EXPIRES = 60;

	/** @var array<int, string> 站点配置涉及的 option 名，一次批量查出 */
	private const OPTION_NAMES = array( 'wnd', 'users_can_register', 'blogname', 'default_role', 'timezone_string', 'gmt_offset' );

	/** @var array<int, string> 允许的 Bulma 配色名 */
	private const COLOR_NAMES = array( 'primary', 'success', 'info', 'link', 'warning', 'danger', 'dark', 'black', 'light' );

	/** @var array<string, mixed> 归一化配置的固定默认值 */
	private const DEFAULTS = array(
		'primaryColor'          => 'primary',
		'secondColor'           => 'primary',
		'cdnEnabled'            => false,
		'cdnUrl'                => '',
		'defaultAvatarUrl'      => '',
		'registrationEnabled'   => false,
		'emailRegisterAllowed'  => true,
		'customUsernameAllowed' => true,
		'agreementPageId'       => 0,
		'defaultRole'           => '',
		'siteName'              => 'Site',
		'timezoneString'        => '+00:00',
		'phoneEnabled'          => false,
		'codeInterval'          => 60,
		'smsRegisterTemplate'   => '',
		'smsVerifyTemplate'     => '',
		'smsProvider'           => '',
		'smsSign'               => '',
		'smsAppId'              => '',
		'mailSender'            => '',
		'ossEnabled'            => false,
		'ossProvider'           => '',
		'ossEndpoint'           => '',
		'ossBaseUrl'            => '',
		'ossDirectory'          => '',
		'ossPrivateEndpoint'    => '',
		'ossPrivateBaseUrl'     => '',
		'privateLinkExpires'    => 600,
		'directUploadBuckets'   => array(),
		'aliyunSecretId'        => '',
		'aliyunSecretKey'       => '',
		'tencentSecretId'       => '',
		'tencentSecretKey'      => '',
		'baiduSecretId'         => '',
		'baiduSecretKey'        => '',
	);

	/** @var array<string, mixed> 归一化后的请求内站点配置 */
	private static array $values = self::DEFAULTS;

	/** @var bool 本请求是否已加载，保证批量查询只执行一次 */
	private static bool $loaded = false;

	// ----------------------------------------------------------------------
	// 用户与注册
	// ----------------------------------------------------------------------

	/**
	 * 默认头像 URL，未配置返回空串。
	 * @return string 默认头像 URL
	 */
	public static function getDefaultAvatarUrl(): string {
		static::ensureLoaded();

		return static::stringOption( 'defaultAvatarUrl' );
	}

	/**
	 * 站点是否开放用户注册（对应 WordPress users_can_register）。
	 * @return bool 开放注册返回 true
	 */
	public static function isRegistrationEnabled(): bool {
		static::ensureLoaded();

		return static::boolOption( 'registrationEnabled' );
	}

	/**
	 * 是否允许邮箱注册。
	 * @return bool 允许返回 true
	 */
	public static function allowsEmailRegister(): bool {
		static::ensureLoaded();

		return static::boolOption( 'emailRegisterAllowed' );
	}

	/**
	 * 注册时是否允许自行设置用户名。
	 * @return bool 允许返回 true
	 */
	public static function allowsCustomUsername(): bool {
		static::ensureLoaded();

		return static::boolOption( 'customUsernameAllowed' );
	}

	/**
	 * 注册协议页面 ID，未配置返回 0。
	 * @return int 页面 ID
	 */
	public static function getAgreementPageId(): int {
		static::ensureLoaded();

		return static::intOption( 'agreementPageId' );
	}

	/**
	 * 新用户默认角色，未配置返回空串。
	 * @return string 角色名
	 */
	public static function getDefaultRole(): string {
		static::ensureLoaded();

		return static::stringOption( 'defaultRole' );
	}

	/**
	 * 站点名称，用作邮件发件人显示名。
	 * @return string 站点名称
	 */
	public static function getSiteName(): string {
		static::ensureLoaded();

		return static::stringOption( 'siteName' );
	}

	/**
	 * 站点时区：对应 WordPress timezone_string 或 gmt_offset 换算的 ±HH:MM，
	 * 供日期入库与本地/GMT 换算使用，未配置时固定 UTC。
	 * @return string 传给 DateTimeZone 构造的站点时区，调用方据此格式化本地时间并换算 GMT
	 */
	public static function getTimezoneString(): string {
		static::ensureLoaded();

		return static::stringOption( 'timezoneString' );
	}

	// ----------------------------------------------------------------------
	// 界面配色
	// ----------------------------------------------------------------------

	/**
	 * 主色调：用于主操作按钮，未配置或非法值回落 primary。
	 * @return string Bulma 配色名
	 */
	public static function getPrimaryColor(): string {
		static::ensureLoaded();

		return static::stringOption( 'primaryColor' );
	}

	/**
	 * 辅色调：用于次要操作按钮，未配置或非法值回落 primary。
	 * @return string Bulma 配色名
	 */
	public static function getSecondColor(): string {
		static::ensureLoaded();

		return static::stringOption( 'secondColor' );
	}

	// ----------------------------------------------------------------------
	// 静态资源 CDN
	// ----------------------------------------------------------------------

	/**
	 * 是否启用静态资源 CDN；还需配置合法的 cdn_url 才会生效。
	 * @return bool 启用返回 true
	 */
	public static function isCdnEnabled(): bool {
		static::ensureLoaded();

		return static::boolOption( 'cdnEnabled' );
	}

	/**
	 * CDN 节点完整 URL，去掉结尾斜杠；非 http/https 视为未配置。
	 * @return string CDN 节点 URL
	 */
	public static function getCdnUrl(): string {
		static::ensureLoaded();

		return static::stringOption( 'cdnUrl' );
	}

	// ----------------------------------------------------------------------
	// 验证码与短信
	// ----------------------------------------------------------------------

	/**
	 * 是否启用手机验证通道。
	 * @return bool 启用返回 true
	 */
	public static function isPhoneEnabled(): bool {
		static::ensureLoaded();

		return static::boolOption( 'phoneEnabled' );
	}

	/**
	 * 验证码发送最小间隔（秒），缺省 60 秒。
	 * @return int 间隔秒数
	 */
	public static function getCodeInterval(): int {
		static::ensureLoaded();

		return static::intOption( 'codeInterval' );
	}

	/**
	 * 注册场景短信模板 ID。
	 * @return string 模板 ID，未配置返回空串
	 */
	public static function getSmsRegisterTemplate(): string {
		static::ensureLoaded();

		return static::stringOption( 'smsRegisterTemplate' );
	}

	/**
	 * 验证场景短信模板 ID。
	 * @return string 模板 ID，未配置返回空串
	 */
	public static function getSmsVerifyTemplate(): string {
		static::ensureLoaded();

		return static::stringOption( 'smsVerifyTemplate' );
	}

	/**
	 * 短信服务商标识。
	 * @return string 服务商标识，未配置返回空串
	 */
	public static function getSmsProvider(): string {
		static::ensureLoaded();

		return static::stringOption( 'smsProvider' );
	}

	/**
	 * 短信签名。
	 * @return string 签名，未配置返回空串
	 */
	public static function getSmsSign(): string {
		static::ensureLoaded();

		return static::stringOption( 'smsSign' );
	}

	/**
	 * 腾讯云短信应用 ID。
	 * @return string 应用 ID，未配置返回空串
	 */
	public static function getSmsAppId(): string {
		static::ensureLoaded();

		return static::stringOption( 'smsAppId' );
	}

	// ----------------------------------------------------------------------
	// 邮件
	// ----------------------------------------------------------------------

	/**
	 * 邮件发信地址。
	 * @return string 发信地址，未配置返回空串
	 */
	public static function getMailSender(): string {
		static::ensureLoaded();

		return static::stringOption( 'mailSender' );
	}

	// ----------------------------------------------------------------------
	// 对象存储
	// ----------------------------------------------------------------------

	/**
	 * 是否开启对象存储。
	 * @return bool 开启返回 true
	 */
	public static function isOssEnabled(): bool {
		static::ensureLoaded();

		return static::boolOption( 'ossEnabled' );
	}

	/**
	 * 对象存储服务商标识。
	 * @return string 服务商标识
	 */
	public static function getOssProvider(): string {
		static::ensureLoaded();

		return static::stringOption( 'ossProvider' );
	}

	/**
	 * 对象存储节点完整 URL，去掉结尾斜杠。
	 * @return string 节点 URL
	 */
	public static function getOssEndpoint(): string {
		static::ensureLoaded();

		return static::stringOption( 'ossEndpoint' );
	}

	/**
	 * 对象存储外网访问 URL，去掉结尾斜杠。
	 * @return string 外网访问 URL
	 */
	public static function getOssBaseUrl(): string {
		static::ensureLoaded();

		return static::stringOption( 'ossBaseUrl' );
	}

	/**
	 * 对象存储节点内子目录，去掉两端斜杠。
	 * @return string 子目录
	 */
	public static function getOssDirectory(): string {
		static::ensureLoaded();

		return static::stringOption( 'ossDirectory' );
	}

	/**
	 * 私有节点完整 URL，去掉结尾斜杠。
	 * @return string 私有节点 URL
	 */
	public static function getOssPrivateEndpoint(): string {
		static::ensureLoaded();

		return static::stringOption( 'ossPrivateEndpoint' );
	}

	/**
	 * 私有节点外网访问 URL，去掉结尾斜杠。
	 * @return string 私有节点外网访问 URL
	 */
	public static function getOssPrivateBaseUrl(): string {
		static::ensureLoaded();

		return static::stringOption( 'ossPrivateBaseUrl' );
	}

	/**
	 * 私有链接默认有效期（秒），最小 60 秒。
	 * @return int 有效期秒数
	 */
	public static function getPrivateLinkExpires(): int {
		static::ensureLoaded();

		return static::intOption( 'privateLinkExpires' );
	}

	/**
	 * 允许浏览器直传的 bucket 列表（小写）。
	 * @return array<int, string> bucket 名列表
	 */
	public static function getDirectUploadBuckets(): array {
		static::ensureLoaded();

		$buckets = static::$values['directUploadBuckets'] ?? array();

		return is_array( $buckets ) ? $buckets : array();
	}

	// ----------------------------------------------------------------------
	// 云服务商密钥
	// ----------------------------------------------------------------------

	/**
	 * 按服务商取 AccessKey ID，与 CloudClientFactory 支持的服务商对齐。
	 * @param string $provider 服务商标识
	 * @return string AccessKey ID
	 */
	public static function getSecretIdFor( string $provider ): string {
		static::ensureLoaded();
		if ( $provider === 'Qcloud' ) {
			return static::stringOption( 'tencentSecretId' );
		}
		if ( $provider === 'BaiduBce' ) {
			return static::stringOption( 'baiduSecretId' );
		}

		return static::stringOption( 'aliyunSecretId' );
	}

	/**
	 * 按服务商取 AccessKey Secret，与 CloudClientFactory 支持的服务商对齐。
	 * @param string $provider 服务商标识
	 * @return string AccessKey Secret
	 */
	public static function getSecretKeyFor( string $provider ): string {
		static::ensureLoaded();
		if ( $provider === 'Qcloud' ) {
			return static::stringOption( 'tencentSecretKey' );
		}
		if ( $provider === 'BaiduBce' ) {
			return static::stringOption( 'baiduSecretKey' );
		}

		return static::stringOption( 'aliyunSecretKey' );
	}

	// ----------------------------------------------------------------------
	// 加载与归一化
	// ----------------------------------------------------------------------

	/**
	 * 持久化缓存版：一次批量查询的结果整份写入 QueryCache，options 表写后按代际失效。
	 * 配置读取不写入查询缓存统计，避免影响响应 meta 的接口缓存口径。
	 * @return void 无返回值
	 */
	public static function loadPersistent(): void {
		if ( static::$loaded ) {
			return;
		}

		$rows = ( new QueryCache() )->getOrLoad(
			array( 'options' ),
			static::class . '::options',
			array(),
			null,
			static function (): array {
				return static::fetchOptionRows();
			},
			false
		);
		static::assignRows( $rows );
	}

	/**
	 * 直接一次批量查询，复用 Options::select() 的多行结果缓存。
	 * @return void 无返回值
	 */
	public static function loadRowCache(): void {
		if ( static::$loaded ) {
			return;
		}

		static::assignRows( static::fetchOptionRows() );
	}

	/**
	 * 按请求复位到固定默认值。
	 * @return void 无返回值
	 */
	public static function reset(): void {
		static::$values = static::DEFAULTS;
		static::$loaded = false;
	}

	/**
	 * 从给定原始数组填充配置，供测试注入。
	 * @param array<string, mixed> $values wnd 原始配置数组
	 * @param array<string, mixed> $native 原生 option 值（option_name => 值），缺省时按默认值处理
	 * @return void 无返回值
	 */
	public static function assign( array $values, array $native = array() ): void {
		$verificationInterval          = static::intValue( $values, 'min_verification_interval' );
		$ossSignExpires                = static::intValue( $values, 'oss_sign_expires', 600 );
		$siteName                      = $native['blogname'] ?? 'Site';
		$defaultUserRole               = $native['default_role'] ?? '';
		static::$values                = array_merge(
			static::DEFAULTS,
			array(
				'primaryColor'          => static::colorValue( $values, 'primary_color' ),
				'secondColor'           => static::colorValue( $values, 'second_color' ),
				'cdnEnabled'            => static::flagValue( $values, 'enable_cdn' ),
				'cdnUrl'                => static::cdnUrlValue( $values, 'cdn_url' ),
				'defaultAvatarUrl'      => static::stringValue( $values, 'default_avatar_url' ),
				'registrationEnabled'   => (bool) ( $native['users_can_register'] ?? false ),
				'emailRegisterAllowed'  => ! static::flagValue( $values, 'disable_email_reg' ),
				'customUsernameAllowed' => ! static::flagValue( $values, 'disable_user_login' ),
				'agreementPageId'       => static::intValue( $values, 'agreement' ),
				'defaultRole'           => is_string( $defaultUserRole ) ? $defaultUserRole : '',
				'siteName'              => is_string( $siteName ) ? $siteName : 'Site',
				'timezoneString'        => static::timezoneStringValue( $native ),
				'phoneEnabled'          => static::flagValue( $values, 'enable_sms' ),
				'codeInterval'          => $verificationInterval > 0 ? $verificationInterval : 60,
				'smsRegisterTemplate'   => static::stringValue( $values, 'sms_template_r' ),
				'smsVerifyTemplate'     => static::stringValue( $values, 'sms_template_v' ),
				'smsProvider'           => static::stringValue( $values, 'sms_sp' ),
				'smsSign'               => static::stringValue( $values, 'sms_sign' ),
				'smsAppId'              => static::stringValue( $values, 'sms_appid' ),
				'mailSender'            => static::stringValue( $values, 'aliyun_dm_account' ),
				'ossEnabled'            => static::flagValue( $values, 'enable_oss' ),
				'ossProvider'           => static::stringValue( $values, 'oss_sp' ),
				'ossEndpoint'           => static::endpointValue( $values, 'oss_endpoint' ),
				'ossBaseUrl'            => static::endpointValue( $values, 'oss_base_url' ),
				'ossDirectory'          => static::dirValue( $values, 'oss_dir' ),
				'ossPrivateEndpoint'    => static::endpointValue( $values, 'oss_endpoint_private' ),
				'ossPrivateBaseUrl'     => static::endpointValue( $values, 'oss_base_url_private' ),
				'privateLinkExpires'    => max( static::MIN_OSS_SIGN_EXPIRES, $ossSignExpires ),
				'directUploadBuckets'   => static::bucketsValue( $values ),
				'aliyunSecretId'        => static::stringValue( $values, 'aliyun_secretid' ),
				'aliyunSecretKey'       => static::stringValue( $values, 'aliyun_secretkey' ),
				'tencentSecretId'       => static::stringValue( $values, 'tencent_secretid' ),
				'tencentSecretKey'      => static::stringValue( $values, 'tencent_secretkey' ),
				'baiduSecretId'         => static::stringValue( $values, 'baidu_secretid' ),
				'baiduSecretKey'        => static::stringValue( $values, 'baidu_secretkey' ),
			)
		);
		static::$loaded = true;
	}

	/**
	 * 首次读取时自动触发加载；同一请求只执行一次。
	 * @return void 无返回值
	 */
	private static function ensureLoaded(): void {
		if ( static::$loaded ) {
			return;
		}

		static::loadRowCache();
	}

	/**
	 * 一次批量查出站点配置涉及的 option 行。
	 * @return array<int, array<string, mixed>> option 行列表
	 */
	private static function fetchOptionRows(): array {
		return ( new Options() )->select(
			array( 'option_name' => static::OPTION_NAMES ),
			array( 'option_name', 'option_value' )
		);
	}

	/**
	 * 将批量查询结果直接归一化为全局配置。
	 * @param array<int, array<string, mixed>> $rows option 行列表
	 * @return void 无返回值
	 */
	private static function assignRows( array $rows ): void {
		$values = array();
		$native = array();
		foreach ( $rows as $row ) {
			$name = $row['option_name'] ?? null;
			if ( ! is_string( $name ) ) {
				continue;
			}
			if ( $name === 'wnd' ) {
				$decoded = maybe_unserialize( $row['option_value'] ?? null );
				$values  = is_array( $decoded ) ? $decoded : array();
				continue;
			}
			$native[ $name ] = $row['option_value'] ?? '';
		}

		static::assign( $values, $native );
	}

	/**
	 * 按字符串类型读取归一化配置。
	 * @param string $key 语义配置键
	 * @return string 配置值
	 */
	private static function stringOption( string $key ): string {
		$value = static::$values[ $key ] ?? '';

		return is_string( $value ) ? $value : '';
	}

	/**
	 * 按布尔类型读取归一化配置。
	 * @param string $key 语义配置键
	 * @return bool 配置值
	 */
	private static function boolOption( string $key ): bool {
		return (bool) ( static::$values[ $key ] ?? false );
	}

	/**
	 * 按整数类型读取归一化配置。
	 * @param string $key 语义配置键
	 * @return int 配置值
	 */
	private static function intOption( string $key ): int {
		$value = static::$values[ $key ] ?? 0;

		return is_int( $value ) ? $value : 0;
	}

	/**
	 * 归一化站点时区：优先合法的 timezone_string，否则按 gmt_offset 生成 ±HH:MM 偏移。
	 * 对齐 wp_timezone_string()，未配置或偏移非法固定 UTC，日期口径不依赖服务器默认时区。
	 *
	 * @param array<string, mixed> $native 原生 option 值（option_name => 值），取其中的时区名与 UTC 偏移
	 * @return string 可直接构造 DateTimeZone 的时区标识，供 PostService 生成与换算日期列
	 */
	private static function timezoneStringValue( array $native ): string {
		$timezone = $native['timezone_string'] ?? '';
		if ( is_string( $timezone ) && trim( $timezone ) !== '' ) {
			$timezone = trim( $timezone );
			try {
				new DateTimeZone( $timezone );

				return $timezone;
			} catch ( Exception $e ) {
				// 库中非法时区名回落 gmt_offset，避免坏配置让文章写入失败。
			}
		}

		$offset       = is_numeric( $native['gmt_offset'] ?? null ) ? (float) $native['gmt_offset'] : 0.0;
		$totalMinutes = (int) round( abs( $offset ) * 60 );
		$sign         = $offset < 0 ? '-' : '+';
		$candidate    = sprintf( '%s%02d:%02d', $sign, intdiv( $totalMinutes, 60 ), $totalMinutes % 60 );

		try {
			new DateTimeZone( $candidate );

			return $candidate;
		} catch ( Exception $e ) {
			// 超出 PHP 支持范围的 gmt_offset 回落 UTC，避免坏配置让文章写入抛 500。
			return '+00:00';
		}
	}

	/**
	 * 读取字符串配置项：只接受标量，空白按空串处理。
	 * @param array<string, mixed> $values 配置数组
	 * @param string $key 键名
	 * @return string 归一化后的字符串
	 */
	private static function stringValue( array $values, string $key ): string {
		$raw = $values[ $key ] ?? '';

		return is_scalar( $raw ) ? trim( (string) $raw ) : '';
	}

	/**
	 * 读取配色选项：只接受预设的 Bulma 色名，空值或非法值回落 primary。
	 * @param array<string, mixed> $values 配置数组
	 * @param string $key 键名
	 * @return string 归一化后的配色名
	 */
	private static function colorValue( array $values, string $key ): string {
		$color = strtolower( static::stringValue( $values, $key ) );

		return in_array( $color, static::COLOR_NAMES, true ) ? $color : 'primary';
	}

	/**
	 * 读取 CDN 节点 URL：仅接受 http/https，去掉结尾斜杠。
	 * @param array<string, mixed> $values 配置数组
	 * @param string $key 键名
	 * @return string 归一化后的 CDN URL，非法时为空串
	 */
	private static function cdnUrlValue( array $values, string $key ): string {
		$url = rtrim( static::stringValue( $values, $key ), '/' );

		return str_starts_with( $url, 'http://' ) || str_starts_with( $url, 'https://' ) ? $url : '';
	}

	/**
	 * 读取整数配置项。
	 * @param array<string, mixed> $values 配置数组
	 * @param string $key 键名
	 * @param int $default 缺省值
	 * @return int 归一化后的整数
	 */
	private static function intValue( array $values, string $key, int $default = 0 ): int {
		$raw = $values[ $key ] ?? $default;

		return is_scalar( $raw ) ? (int) $raw : $default;
	}

	/**
	 * 读取 1 表示开启的开关配置项。
	 * @param array<string, mixed> $values 配置数组
	 * @param string $key 键名
	 * @return bool 值为 1 返回 true
	 */
	private static function flagValue( array $values, string $key ): bool {
		return static::intValue( $values, $key ) === 1;
	}

	/**
	 * 读取节点 URL：去掉首尾空白与结尾斜杠。
	 * @param array<string, mixed> $values 配置数组
	 * @param string $key 键名
	 * @return string 归一化后的 URL
	 */
	private static function endpointValue( array $values, string $key ): string {
		return rtrim( static::stringValue( $values, $key ), '/' );
	}

	/**
	 * 读取节点内子目录：去掉首尾空白与两端斜杠。
	 * @param array<string, mixed> $values 配置数组
	 * @param string $key 键名
	 * @return string 归一化后的子目录
	 */
	private static function dirValue( array $values, string $key ): string {
		return trim( static::stringValue( $values, $key ), '/' );
	}

	/**
	 * 读取允许浏览器直传的 bucket 列表，支持逗号分隔字符串与数组。
	 * @param array<string, mixed> $values 配置数组
	 * @return array<int, string> 小写 bucket 名列表
	 */
	private static function bucketsValue( array $values ): array {
		$raw = $values['oss_direct_bucket'] ?? '';
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$buckets = array();
		foreach ( $raw as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$bucket = strtolower( trim( (string) $item ) );
			if ( $bucket !== '' ) {
				$buckets[] = $bucket;
			}
		}

		return $buckets;
	}
}
