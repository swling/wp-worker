<?php
declare( strict_types=1 );

namespace App\Api\Query\Admin;

use App\Api\QueryApi;
use App\Http\HttpException;
use App\Http\Request;
use function is_administrator;
use function is_user_logged_in;
use function wkr_get_config;

/**
 * GET /api/query/admin/config
 *
 * 读取插件配置，供系统设置页回填。配置可能含敏感项，只给管理员读取；
 * option 名由 wkr_get_config() 封装，前端不感知。单条查询不走缓存。
 */
final class Config extends QueryApi {
	/**
	 * @param Request $request 当前请求
	 * @return void 无返回值，未登录 401、无能力 403
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		unset( $request );
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Authentication required' );
		}
		if ( ! is_administrator() ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}
	}

	/**
	 * 配置查询无参数，清空参数数组。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		unset( $request );
		$this->queryArgs = array();
	}

	/**
	 * 读取配置数组。
	 * @return array<string, mixed> 配置数据
	 */
	#[\Override]
	protected function query(): array {
		return wkr_get_config();
	}
}
