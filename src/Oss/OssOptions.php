<?php
declare( strict_types=1 );

namespace App\Oss;

use App\DB\Table\Options;

/**
 * 对象存储配置读取：直接复用插件已写入的 option 'wnd' 数组，不另建配置项。
 *
 * 键名与 wnd-frontend 后台「对象存储」表单保持一致（enable_oss / oss_sp /
 * oss_endpoint / oss_base_url / oss_dir / oss_endpoint_private /
 * oss_base_url_private / oss_sign_expires / oss_direct_bucket），密钥按服务商
 * 取 aliyun_secretid/aliyun_secretkey 或 tencent_secretid/tencent_secretkey。
 */
final class OssOptions {
	/** @var array<string, mixed> */
	private readonly array $values;

	/**
	 * @param ?array<string, mixed> $values 显式配置数组；省略时读取 option 'wnd'
	 */
	public function __construct( ?array $values = null ) {
		$option = $values ?? ( new Options() )->getValue( 'wnd' );
		$this->values = is_array( $option ) ? $option : array();
	}

	/**
	 * @return bool 是否开启对象存储
	 */
	public function isEnabled(): bool {
		return (bool) ( $this->values['enable_oss'] ?? false );
	}

	/**
	 * @return string 服务商标识，Aliyun / Qcloud
	 */
	public function getProvider(): string {
		return trim( (string) ( $this->values['oss_sp'] ?? '' ) );
	}

	/**
	 * @return string 常规节点完整 URL
	 */
	public function getEndpoint(): string {
		return rtrim( trim( (string) ( $this->values['oss_endpoint'] ?? '' ) ), '/' );
	}

	/**
	 * @return string 常规节点外网访问 URL
	 */
	public function getBaseUrl(): string {
		return rtrim( trim( (string) ( $this->values['oss_base_url'] ?? '' ) ), '/' );
	}

	/**
	 * @return string 节点内的子目录
	 */
	public function getDir(): string {
		return trim( (string) ( $this->values['oss_dir'] ?? '' ), '/' );
	}

	/**
	 * @return string 私有节点完整 URL
	 */
	public function getPrivateEndpoint(): string {
		return rtrim( trim( (string) ( $this->values['oss_endpoint_private'] ?? '' ) ), '/' );
	}

	/**
	 * @return string 私有节点外网访问 URL
	 */
	public function getPrivateBaseUrl(): string {
		return rtrim( trim( (string) ( $this->values['oss_base_url_private'] ?? '' ) ), '/' );
	}

	/**
	 * @return int 私有链接有效期（秒）
	 */
	public function getSignExpires(): int {
		return max( 60, (int) ( $this->values['oss_sign_expires'] ?? 600 ) );
	}

	/**
	 * @return array<int, string> 允许浏览器直传的临时 bucket 名（小写）
	 */
	public function getDirectBuckets(): array {
		$raw = $this->values['oss_direct_bucket'] ?? '';
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}

		return array_values( array_filter( array_map(
			static fn ( mixed $item ): string => strtolower( trim( is_scalar( $item ) ? (string) $item : '' ) ),
			is_array( $raw ) ? $raw : array()
		) ) );
	}

	/**
	 * @return string 当前服务商的 AccessKey ID
	 */
	public function getSecretId(): string {
		return $this->getSecretIdFor( $this->getProvider() );
	}

	/**
	 * @return string 当前服务商的 AccessKey Secret
	 */
	public function getSecretKey(): string {
		return $this->getSecretKeyFor( $this->getProvider() );
	}

	/**
	 * 按指定服务商取密钥：临时节点签名允许请求方自带 provider，不能混用另一家的密钥。
	 *
	 * @param string $provider 服务商标识
	 * @return string 对应服务商的 AccessKey ID
	 */
	public function getSecretIdFor( string $provider ): string {
		$key = $provider === 'Qcloud' ? 'tencent_secretid' : 'aliyun_secretid';

		return trim( (string) ( $this->values[ $key ] ?? '' ) );
	}

	/**
	 * @param string $provider 服务商标识
	 * @return string 对应服务商的 AccessKey Secret
	 */
	public function getSecretKeyFor( string $provider ): string {
		$key = $provider === 'Qcloud' ? 'tencent_secretkey' : 'aliyun_secretkey';

		return trim( (string) ( $this->values[ $key ] ?? '' ) );
	}
}
