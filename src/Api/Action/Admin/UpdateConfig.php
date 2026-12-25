<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Api\ActionApiAdmin;
use App\Http\HttpException;
use App\Http\Request;
use App\SiteOptions;
use function wkr_get_config;
use function wkr_update_config;

/**
 * POST /api/action/admin/update-config
 *
 * 写入插件配置，请求体 { config: { ... } }：只覆盖请求中声明的键，其余组保持不变。
 * option 名由 wkr_get_config() / wkr_update_config() 封装，前端不感知；管理员权限由基类裁决。
 */
final class UpdateConfig extends ActionApiAdmin {
	/** @var array<string, mixed> 待写入的配置 */
	private array $config = array();

	/**
	 * 解析并校验配置分区，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，config 缺失或非数组抛 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$body = $request->getBodyData();
		if ( ! isset( $body['config'] ) || ! is_array( $body['config'] ) ) {
			throw HttpException::validationError( array( 'config' => 'config must be an object' ) );
		}

		$config = $body['config'];
		foreach ( $config as $key => $value ) {
			if ( is_string( $value ) ) {
				$config[ $key ] = trim( $value );
			}
		}

		$this->config = $config;
	}

	/**
	 * 写入配置。
	 * @return array<string, mixed> 写入的配置
	 */
	#[\Override]
	protected function execute(): array {
		$config = array_merge( wkr_get_config(), $this->config );
		wkr_update_config( $config );
		// 同一请求后续若再读站点配置，不应拿到写入前的旧值。
		SiteOptions::reset();

		return array( 'config' => $this->config );
	}
}
