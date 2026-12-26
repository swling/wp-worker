<?php
declare( strict_types=1 );

namespace App\Api\Query;

use App\Api\QueryApi;
use App\DB\Table\Users;
use App\Http\HttpException;
use App\Http\Request;
use function is_administrator;

/**
 * GET /api/query/user?id=1
 *
 * 按 WordPress 用户 ID 读取简要资料，字段限定在 COLUMNS 白名单内；
 * 登录用户只能读自己，管理员可读任意用户。参数非法返回 400，
 * 越权返回 403，用户不存在返回 404。
 */
final class User extends QueryApi {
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
	 * 权限：登录用户只能读自己，管理员可读任意用户；ID 非法留给 parseData 报 400。
	 * @param Request $request 当前请求
	 * @return void 无返回值，未登录 401、越权 403
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( $this->currentUser === null ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}

		$targetId = static::readUserId( $request );
		if ( $targetId === 0 ) {
			return;
		}
		if ( $targetId === $this->currentUser->id || is_administrator() ) {
			return;
		}

		throw HttpException::forbidden( 'forbidden', 'Only own user is available' );
	}

	/**
	 * 解析并校验用户 ID，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，ID 非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$id = static::readUserId( $request );
		if ( $id === 0 ) {
			throw HttpException::badRequest( 'invalid_user_id', 'User ID must be a positive integer' );
		}

		$this->queryArgs = array( 'id' => $id );
	}

	/**
	 * 从 URL 读取用户 ID，非法值按 0 处理。
	 * @param Request $request 当前请求
	 * @return int 用户 ID，0 表示未传或非法
	 */
	private static function readUserId( Request $request ): int {
		$raw = $request->getQueryString( 'id' );
		if ( $raw === null || $raw === '' || ! ctype_digit( $raw ) ) {
			return 0;
		}

		$id = (int) $raw;

		return $id > 0 ? $id : 0;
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
