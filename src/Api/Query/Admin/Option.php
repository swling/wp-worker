<?php
declare( strict_types=1 );

namespace App\Api\Query\Admin;

use App\Api\QueryApi;
use App\DB\Table\Options;
use App\Http\HttpException;
use App\Http\Request;
use function is_administrator;
use function is_user_logged_in;
use function maybe_unserialize;

/**
 * GET /api/query/admin/option?name=site_title
 *
 * 按选项名读取一个站点选项，供设置页回填。选项可能包含敏感配置，
 * 因此只给管理员读取；单条主键式查询不走查询缓存。
 */
final class Option extends QueryApi {
	/**
	 * @param Request $request 当前请求
	 * @return void 无返回值，未登录 401、无能力 403
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Authentication required' );
		}
		if ( ! is_administrator() ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}
	}

	/**
	 * 解析并校验选项名，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，选项名非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$name = $request->getQueryString( 'name' );
		if ( $name === null || trim( $name ) === '' ) {
			throw HttpException::badRequest( 'invalid_option_name', 'option.name is required' );
		}

		$this->queryArgs = array( 'name' => trim( $name ) );
	}

	/**
	 * 读取选项行。
	 * @return array<string, mixed> 选项数据
	 */
	#[\Override]
	protected function query(): array {
		$row = ( new Options() )->find(
			array( 'option_name' => $this->queryArgs['name'] ),
			array( 'option_name', 'option_value', 'autoload' )
		);
		if ( $row === null ) {
			throw HttpException::notFound( 'option_not_found', 'Option not found' );
		}

		return array(
			'name'     => $row['option_name'],
			'value'    => maybe_unserialize( $row['option_value'] ),
			'autoload' => $row['autoload'],
		);
	}
}
