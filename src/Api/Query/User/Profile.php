<?php
declare( strict_types=1 );

namespace App\Api\Query\User;

use App\Api\QueryApi;
use App\DB\Table\Users;
use App\Http\HttpException;
use App\Http\Request;

/**
 * GET /api/query/user/profile?id=1
 *
 * 分层路径示例：按 WordPress 用户 ID 读取资料，逻辑与 User 接口相同；
 * 字段限定在 COLUMNS 白名单内，参数非法返回 400，用户不存在返回 404。
 */
final class Profile extends QueryApi {
	/** @var array<int, string> */
	private const COLUMNS = array(
		'ID',
		'user_login',
		'user_nicename',
		'user_email',
		'user_url',
		'user_registered',
		'display_name',
	);

	/**
	 * 解析并校验用户 ID，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，ID 非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$id = $request->getQueryString( 'id' );

		if ( $id === null || $id === '' || ! ctype_digit( $id ) || (int) $id < 1 ) {
			throw HttpException::badRequest( 'invalid_user_id', '用户 ID 必须为正整数' );
		}

		$this->queryArgs = array( 'id' => (int) $id );
	}

	/**
	 * 读取用户行。
	 * @return array<string, mixed> 用户数据
	 */
	#[\Override]
	protected function query(): array {
		$users = new Users();
		$user  = $users->find( array( 'ID' => (int) $this->queryArgs['id'] ), static::COLUMNS );

		if ( ! is_array( $user ) || $user === array() ) {
			throw HttpException::notFound( 'user_not_found', '指定的用户不存在' );
		}

		return $user;
	}
}
