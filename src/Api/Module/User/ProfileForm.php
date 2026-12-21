<?php
declare( strict_types=1 );

namespace App\Api\Module\User;

use App\Api\ModuleApiForm;
use App\DB\Table\Users;
use App\Form\FormBuilder;
use App\Http\HttpException;
use App\Http\Request;
use function wkr_get_avatar_url;
use function wkr_get_user_meta;

/**
 * 用户资料编辑模块：GET /api/module/user/profile-form。
 *
 * 头像、名称、网站、简介四项，登录用户只能编辑自己；简介富文本不开放插图上传。
 * 初值由本类从 users 表与 user meta 读取，提交走 action/user/update-profile。
 */
final class ProfileForm extends ModuleApiForm {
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
	 * 用 FormBuilder 声明资料表单结构，初值读当前用户，直接作为 type=form 的 structure 输出。
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildFormStructure(): array {
		$userId = $this->currentUser === null ? 0 : $this->currentUser->id;
		$user   = ( new Users() )->get( $userId );

		$displayName = is_array( $user ) ? (string) ( $user['display_name'] ?? '' ) : '';
		$userUrl     = is_array( $user ) ? (string) ( $user['user_url'] ?? '' ) : '';
		$description = wkr_get_user_meta( $userId, 'description' );

		$builder = new FormBuilder();
		$builder->setAction( 'user/update-profile' );
		$builder->setPayloadRoot( 'user' );
		$builder->setSubmit( __( 'Save', 'wkr' ) );
		$builder->setSavedMessage( __( 'Saved', 'wkr' ) );
		$builder->setRequiredMessage( __( 'Please fill in all required fields', 'wkr' ) );

		$builder->addImageUpload( array(
			'name'  => 'avatar',
			'label' => __( 'Avatar', 'wkr' ),
			'props' => array(
				'metaKey'    => 'avatar',
				'postParent' => 0,
				'imgWidth'   => 96,
				'imgHeight'  => 96,
				'cropWidth'  => 400,
				'cropHeight' => 400,
				'thumbnail'  => wkr_get_avatar_url( $userId ),
			),
		) );
		$builder->addText( array(
			'name'     => 'display_name',
			'label'    => __( 'Name', 'wkr' ),
			'value'    => $displayName,
			'required' => true,
		) );
		$builder->addUrl( array(
			'name'  => 'user_url',
			'label' => __( 'Website', 'wkr' ),
			'value' => $userUrl,
		) );
		$builder->addRichText( array(
			'name'  => 'description',
			'label' => __( 'Bio', 'wkr' ),
			'value' => is_string( $description ) ? $description : '',
			'props' => array( 'allowImage' => false ),
		) );

		return $builder->getStructure();
	}
}
