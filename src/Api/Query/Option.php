<?php
declare( strict_types=1 );

namespace App\Api\Query;

use App\Api\QueryApi;
use App\DB\Table\Options;
use App\Http\HttpException;
use App\Http\Request;
use function current_user_can;
use function is_user_logged_in;
use function maybe_unserialize;

/**
 * GET /api/query/option?name=site_title
 *
 * 按选项名读取一个站点选项，供设置页回填。选项可能包含敏感配置，
 * 因此只给持有 manage_options 的管理员读取；单条主键式查询不走缓存。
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
		if ( ! current_user_can( 'manage_options' ) ) {
			throw HttpException::forbidden( 'forbidden', 'manage_options required' );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$name = $request->queryString( 'name' );
		if ( $name === null || trim( $name ) === '' ) {
			throw HttpException::badRequest( 'invalid_option_name', 'option.name is required' );
		}

		return array( 'name' => trim( $name ) );
	}

	/**
	 * @param array<string, mixed> $queryArgs
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query( array $queryArgs ): array {
		$row = ( new Options() )->find(
			array( 'option_name' => $queryArgs['name'] ),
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
