<?php
declare( strict_types=1 );

namespace App\Cloud\Storage;

use InvalidArgumentException;

/**
 * 对象存储实例工厂：按服务商选择签名实现，密钥由调用方从配置注入。
 */
final class ObjectStorageFactory {
	/**
	 * @param string $provider 服务商标识，Aliyun / Qcloud
	 * @param string $endpoint 存储节点完整 URL
	 * @param string $secretId 云平台 AccessKey ID
	 * @param string $secretKey 云平台 AccessKey Secret
	 * @return ObjectStorage 对应服务商的签名实例
	 */
	public static function create( string $provider, string $endpoint, string $secretId, string $secretKey ): ObjectStorage {
		if ( $endpoint === '' || $secretId === '' || $secretKey === '' ) {
			throw new InvalidArgumentException( 'OSS endpoint and credentials are required' );
		}

		return match ( $provider ) {
			'Aliyun' => new ObjectStorageAliyun( $secretId, $secretKey, $endpoint ),
			'Qcloud' => new ObjectStorageQcloud( $secretId, $secretKey, $endpoint ),
			default  => throw new InvalidArgumentException( 'Unsupported OSS provider: ' . $provider ),
		};
	}
}
