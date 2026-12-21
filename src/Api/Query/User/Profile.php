<?php
declare( strict_types=1 );

namespace App\Api\Query\User;

use App\Api\QueryApi;
use App\DB\Table\Users;
use App\DB\Table\WndUsers;
use App\Http\HttpException;
use App\Http\Request;
use function apply_filters;
use function is_administrator;
use function wkr_get_avatar_url;

/**
 * GET /api/query/user/profile?id=1
 *
 * 按 WordPress 用户 ID 读取资料，把 wnd_users 统计与头像平铺合并进结果；
 * 头像按插件 wnd_get_avatar_url 的顺序解析：仓库附件优先、第三方 URL 次之、
 * 均无则用 wnd 配置里的默认头像。返回前经 wkr_get_profile 过滤器，回调
 * 第二参数是用户 ID。登录用户只能读自己，管理员可读任意用户。参数非法
 * 返回 400，越权返回 403，用户不存在返回 404。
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
	 * 权限：登录用户可读自己，管理员可读任意用户；ID 非法留给 parseData 报 400。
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

		throw HttpException::forbidden( 'forbidden', 'Only own profile is available' );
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
		if ( $raw === null || $raw === '' ) {
			return 0;
		}
		if ( ! ctype_digit( $raw ) ) {
			return 0;
		}

		$id = (int) $raw;

		return $id > 0 ? $id : 0;
	}

	/**
	 * 读取用户行，平铺合并 wnd_users 统计与头像，再过 wkr_get_profile 过滤器。
	 * @return array<string, mixed> 用户数据
	 */
	#[\Override]
	protected function query(): array {
		$userId = (int) $this->queryArgs['id'];
		$users  = new Users();
		$user   = $users->find( array( 'ID' => $userId ), static::COLUMNS );

		if ( ! is_array( $user ) || $user === array() ) {
			throw HttpException::notFound( 'user_not_found', 'User not found' );
		}

		$profile = $user;
		$wndUser = ( new WndUsers() )->find( array( 'user_id' => $userId ) );
		if ( is_array( $wndUser ) ) {
			unset( $wndUser['ID'], $wndUser['user_id'] );
			$profile = array_merge( $profile, $wndUser );
		}

		$profile['avatar_url'] = wkr_get_avatar_url( $userId );

		return (array) apply_filters( 'wkr_get_profile', $profile, $userId );
	}
}
