<?php
declare( strict_types=1 );

namespace App\Getway;

use App\Cloud\Client\CloudClient;
use App\Cloud\Client\CloudClientAliyun;
use App\Cloud\Client\CloudClientAliyunROA;
use App\Cloud\Client\CloudClientBaiduBce;
use App\Cloud\Client\CloudClientQcloud;
use App\SiteOptions;
use LogicException;
use RuntimeException;
use function apply_filters;

/**
 * 云平台签名客户端工厂：移植自 wnd-frontend 的 Wnd\Getway\Wnd_Cloud_Client 的服务选择与密钥读取。
 * 负责配置衔接（option wnd 密钥、wkr_cloud_client_access_info 过滤器）与服务商实例化，
 * 签名实现在 App\Cloud\Client 下；支持插件全部四种服务商。
 */
final class CloudClientFactory {
	/** @var array<string, class-string<CloudClient>> 服务商到实现类的映射；密钥键由 SiteOptions 收口 */
	private const PROVIDERS = array(
		'Aliyun'    => CloudClientAliyun::class,
		'AliyunROA' => CloudClientAliyunROA::class,
		'Qcloud'    => CloudClientQcloud::class,
		'BaiduBce'  => CloudClientBaiduBce::class,
	);

	/**
	 * 按服务商创建签名客户端。
	 *
	 * @param string $provider 服务商标识
	 * @param string $product  云产品标识，如 DM / sms / oss / captcha
	 * @param string $endpoint 服务端点，如对象存储的 endpoint
	 * @return CloudClient 对应的签名客户端
	 * @throws RuntimeException 密钥未配置时抛出
	 * @throws LogicException 服务商未支持时抛出
	 */
	public static function create( string $provider, string $product = '', string $endpoint = '' ): CloudClient {
		$keys = static::getApiKey( $provider, $product, $endpoint );
		if ( $keys['secret_id'] === '' || $keys['secret_key'] === '' ) {
			throw new RuntimeException( 'Cloud credentials are not configured for ' . $provider );
		}

		$class = static::PROVIDERS[ $provider ];

		return new $class( $keys['secret_id'], $keys['secret_key'] );
	}

	/**
	 * 读取服务商密钥；特定服务商、产品或端点可经过滤器单独指定。
	 *
	 * @param string $provider 服务商标识
	 * @param string $product  云产品标识，如 DM / sms / oss / captcha
	 * @param string $endpoint 服务端点，如对象存储的 endpoint
	 * @return array{secret_id: string, secret_key: string} 密钥对
	 * @throws LogicException 服务商未支持时抛出
	 */
	public static function getApiKey( string $provider, string $product = '', string $endpoint = '' ): array {
		static::checkProvider( $provider );

		// 用于对特定云服务商的特定产品，配置特定的密匙，数据格式： ['secret_id'  => 'xxx', 'secret_key' => 'xxx']
		$accessInfo = apply_filters( 'wkr_cloud_client_access_info', array(), $provider, $product, $endpoint );
		if ( is_array( $accessInfo ) && $accessInfo !== array() ) {
			return array(
				'secret_id'  => trim( (string) ( $accessInfo['secret_id'] ?? '' ) ),
				'secret_key' => trim( (string) ( $accessInfo['secret_key'] ?? '' ) ),
			);
		}

		return array(
			'secret_id'  => SiteOptions::getSecretIdFor( $provider ),
			'secret_key' => SiteOptions::getSecretKeyFor( $provider ),
		);
	}

	/**
	 * 判断指定服务商的密钥是否已配置。
	 *
	 * @param string $provider 服务商标识
	 * @param string $product  云产品标识，如 DM / sms / oss / captcha
	 * @param string $endpoint 服务端点，如对象存储的 endpoint
	 * @return bool 服务商已支持且密钥齐全返回 true
	 */
	public static function hasCredentials( string $provider, string $product = '', string $endpoint = '' ): bool {
		$item = static::PROVIDERS[ $provider ] ?? null;
		if ( $item === null ) {
			return false;
		}

		$keys = static::getApiKey( $provider, $product, $endpoint );

		return $keys['secret_id'] !== '' && $keys['secret_key'] !== '';
	}

	/**
	 * 检测云平台服务商是否有效。
	 * @param string $provider 服务商标识
	 * @return void 无返回值，未支持时抛出
	 * @throws LogicException 服务商未支持时抛出
	 */
	private static function checkProvider( string $provider ): void {
		if ( ! isset( static::PROVIDERS[ $provider ] ) ) {
			throw new LogicException( 'Error: [' . $provider . ']. Only supports: ' . implode( ' | ', array_keys( static::PROVIDERS ) ) );
		}
	}
}
