<?php
declare( strict_types=1 );

namespace App\Api;

use App\Http\HttpException;
use App\Http\Request;

/**
 * 面板模块基类：默认要求已登录用户，公开主题模块继续继承 ModuleApi。
 */
abstract class UserModuleApi extends ModuleApi {
	/**
	 * 把根基类权限钩子接到全局登录态，不在模块里重复查库。
	 * @param Request $request 当前请求
	 * @return void 无返回值，未登录抛 401
	 */
	#[\Override]
	final protected function checkAccess( Request $request ): void {
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
	}
}
