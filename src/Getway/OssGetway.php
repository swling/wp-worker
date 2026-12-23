<?php
declare( strict_types=1 );

namespace App\Getway;

use App\Cloud\Storage\ObjectStorage;
use App\Cloud\Storage\ObjectStorageFactory;
use App\SiteOptions;
use InvalidArgumentException;

/**
 * 对象存储网关：只负责站点配置衔接与厂商签名实例创建。
 *
 * 与 CloudClientFactory 同角色：构造时从 SiteOptions 读配置快照，
 * 按服务商与节点产出 ObjectStorage 实例；URL 拼装、票据字段组装、
 * 节点准入与协议编排均在 Service / Action / App\Cloud\Storage 各层，本类不参与。
 * 不设单例，每次调用新建实例，worker 多域名因此天然隔离。
 */
final class OssGetway {
	/** @var bool 是否开启对象存储 */
	private readonly bool $ossEnabled;

	/** @var string 服务商标识，Aliyun / Qcloud */
	private readonly string $ossProvider;

	/** @var string 常规节点完整 URL */
	private readonly string $ossEndpoint;

	/** @var string 私有节点完整 URL */
	private readonly string $ossPrivateEndpoint;

	/** @var array<string, string> 服务商到 AccessKey ID 的映射 */
	private readonly array $secretIds;

	/** @var array<string, string> 服务商到 AccessKey Secret 的映射 */
	private readonly array $secretKeys;

	/**
	 * 构造时统一从 SiteOptions 读取当前站点配置到只读属性。
	 */
	public function __construct() {
		$this->ossEnabled         = SiteOptions::isOssEnabled();
		$this->ossProvider        = SiteOptions::getOssProvider();
		$this->ossEndpoint        = SiteOptions::getOssEndpoint();
		$this->ossPrivateEndpoint = SiteOptions::getOssPrivateEndpoint();
		$this->secretIds          = array(
			'Aliyun' => SiteOptions::getSecretIdFor( 'Aliyun' ),
			'Qcloud' => SiteOptions::getSecretIdFor( 'Qcloud' ),
		);
		$this->secretKeys         = array(
			'Aliyun' => SiteOptions::getSecretKeyFor( 'Aliyun' ),
			'Qcloud' => SiteOptions::getSecretKeyFor( 'Qcloud' ),
		);
	}

	/**
	 * 是否开启对象存储，供附件与直传业务判断是否需要走 OSS。
	 *
	 * @return bool 开启返回 true
	 */
	public function isEnabled(): bool {
		return $this->ossEnabled;
	}

	/**
	 * 是否配置了私有节点，供附件业务判断公开 URL 与私有签名链接。
	 *
	 * @return bool 私有节点已配置返回 true
	 */
	public function hasPrivateEndpoint(): bool {
		return $this->ossPrivateEndpoint !== '';
	}

	/**
	 * 按是否私有存储选择站点节点并创建签名实例。
	 *
	 * @param bool $isPrivate 是否使用私有节点
	 * @return ObjectStorage 对应节点的签名实例
	 * @throws InvalidArgumentException 未开启 OSS 或私有节点未配置
	 */
	public function createStorage( bool $isPrivate ): ObjectStorage {
		$this->assertEnabled();

		$provider = $this->ossProvider;
		$endpoint = $this->ossEndpoint;
		if ( $isPrivate ) {
			if ( $this->ossPrivateEndpoint === '' ) {
				throw new InvalidArgumentException( 'Private OSS endpoint is not configured' );
			}
			$endpoint = $this->ossPrivateEndpoint;
		}

		return ObjectStorageFactory::create( $provider, $endpoint, $this->secretIds[ $provider ] ?? '', $this->secretKeys[ $provider ] ?? '' );
	}

	/**
	 * 按请求指定的服务商与临时节点创建签名实例。
	 *
	 * @param string $provider 对象存储服务商
	 * @param string $endpoint 临时节点地址
	 * @return ObjectStorage 对应节点的签名实例
	 * @throws InvalidArgumentException 未开启 OSS 或节点/密钥不合法
	 */
	public function createDirectStorage( string $provider, string $endpoint ): ObjectStorage {
		$this->assertEnabled();

		return ObjectStorageFactory::create( $provider, $endpoint, $this->secretIds[ $provider ] ?? '', $this->secretKeys[ $provider ] ?? '' );
	}

	/**
	 * 未开启对象存储时拒绝创建签名实例，避免空节点签出无效链接。
	 *
	 * @return void 无返回值
	 */
	private function assertEnabled(): void {
		if ( ! $this->ossEnabled ) {
			throw new InvalidArgumentException( 'Object storage is disabled' );
		}
	}
}
