<?php
declare( strict_types=1 );

namespace App\Api\Query\Auth;

use App\Api\QueryApi;
use App\Http\Request;
use App\Auth\Auth;
use App\Auth\CapabilityMap;

/**
 * GET /api/query/auth/session
 *
 * 返回当前令牌对应的用户与能力；未登录时返回 logged_in=false，不抛 401，
 * 便于面板与外部客户端用一次请求判断登录态。不读缓存、不写业务表。
 */
final class Session extends QueryApi {
	/** 会话结果不能缓存，否则令牌失效后仍会被判定为已登录。 */
	protected bool $cacheEnabled = false;

	// 当前请求，validate() 保存，供 query() 读取令牌。
	protected Request $request;

	/**
	 * @param Request $request 当前请求
	 * @return array<string, mixed> 本类不传参数，请求保存在属性中
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$this->request = $request;

		return array();
	}

	/**
	 * @param array<string, mixed> $queryArgs 未使用
	 * @return array<string, mixed> logged_in / user / capabilities
	 */
	#[\Override]
	protected function query( array $queryArgs ): array {
		$user = Auth::resolveUser( $this->request, $this->database );

		if ( $user === null ) {
			return array(
				'logged_in'    => false,
				'user'         => null,
				'capabilities' => array(),
			);
		}

		$capabilities = array_keys( CapabilityMap::forRoles( $user->roles ) );
		sort( $capabilities );

		return array(
			'logged_in'    => true,
			'user'         => array(
				'id'    => $user->id,
				'roles' => $user->roles,
			),
			'capabilities' => $capabilities,
		);
	}
}
