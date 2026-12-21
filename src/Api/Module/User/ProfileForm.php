<?php
declare( strict_types=1 );

namespace App\Api\Module\User;

use App\Api\ModuleApiVue;
use App\DB\Table\Users;
use App\Http\HttpException;
use App\Http\Request;
use function wkr_get_avatar_url;
use function wkr_get_user_meta;

/**
 * 用户资料编辑模块：GET /api/module/user/profile-form。
 *
 * 参考插件 Wnd_Profile_Form 的头像、名称、网站、简介四项，登录用户只能编辑自己。
 * 初值由本类从 users 表与 user meta 读取，提交走 action/user/update-profile。
 */
final class ProfileForm extends ModuleApiVue {
	/**
	 * 菜单声明：归到账号分组，登录用户可见。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'Profile',
			'group' => 'Account',
			'icon'  => 'user-pen',
			'role'  => 'user',
			'order' => 60,
		);
	}

	/**
	 * 鉴权：要求登录；目标固定为当前用户，不读 URL 参数避免越权。
	 * @param Request $request 当前请求
	 * @return void 未登录抛 401
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( $this->currentUser === null ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
	}

	/**
	 * 下发当前用户资料与文案；模板不跑 PHP。
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildModuleData(): array {
		$userId = $this->currentUser === null ? 0 : $this->currentUser->id;
		$user   = ( new Users() )->get( $userId );

		$displayName = is_array( $user ) ? (string) ( $user['display_name'] ?? '' ) : '';
		$userUrl     = is_array( $user ) ? (string) ( $user['user_url'] ?? '' ) : '';

		$description = wkr_get_user_meta( $userId, 'description' );

		return array(
			'profile' => array(
				'display_name' => $displayName,
				'user_url'     => $userUrl,
				'description'  => is_string( $description ) ? $description : '',
				'avatar_url'   => wkr_get_avatar_url( $userId ),
			),
			'i18n' => array(
				'avatar'  => __( 'Avatar', 'wkr' ),
				'name'    => __( 'Name', 'wkr' ),
				'website' => __( 'Website', 'wkr' ),
				'bio'     => __( 'Bio', 'wkr' ),
				'save'    => __( 'Save', 'wkr' ),
				'saved'   => __( 'Saved', 'wkr' ),
			),
		);
	}
}
