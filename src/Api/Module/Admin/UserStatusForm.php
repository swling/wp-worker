<?php
declare( strict_types=1 );

namespace App\Api\Module\Admin;

use App\Api\ModuleApiVue;
use App\DB\Table\Users;
use App\Http\HttpException;
use App\Http\Request;
use function get_user_meta;

/**
 * 用户封禁状态表单模块：GET /api/module/admin/user-status-form?user_id=12。
 *
 * 供 Users 列表的 Status 按钮经 wkr_ajax_modal 弹窗加载，对齐插件
 * Wnd_Account_Status_Form：单选封禁 / 解封并标出当前状态，提交走
 * action/admin/update-user-status。权限与用户定位沿用管理员门槛。
 */
final class UserStatusForm extends ModuleApiVue {
	/** @var int 目标用户 ID */
	private int $editingUserId = 0;

	/** @var string 当前状态 */
	private string $currentStatus = 'ok';

	/**
	 * 鉴权：匿名先挡，再按管理员门槛，最后按 URL 的 user_id 定位用户。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，鉴权失败抛 401 / 403 / 404
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
		if ( ! is_administrator() ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}

		$userId = $this->readUserId( $request );
		if ( $userId <= 0 ) {
			throw HttpException::validationError( array( 'user_id' => 'user_id is required' ) );
		}

		if ( ( new Users() )->get( $userId ) === null ) {
			throw HttpException::notFound( 'not_found', 'User not found' );
		}

		$status = get_user_meta( $userId, 'status' );
		$this->currentStatus = is_string( $status ) && $status !== '' ? $status : 'ok';
		$this->editingUserId = $userId;
	}

	/**
	 * 下发表单数据：目标 ID、当前状态、选项与文案；模板不跑 PHP。
	 *
	 * @return array<string, mixed> 前端初始化数据
	 */
	#[\Override]
	protected function buildModuleData(): array {
		return array(
			'user_id'        => $this->editingUserId,
			'current_status' => $this->currentStatus,
			'i18n'           => array(
				'submit'     => __( 'Submit', 'wkr' ),
				'submitting' => __( 'Saving…', 'wkr' ),
				'cancel'     => __( 'Cancel', 'wkr' ),
				'ban'        => __( 'Ban user', 'wkr' ),
				'unban'      => __( 'Unban user', 'wkr' ),
			),
		);
	}

	/**
	 * 读取编辑目标 ID：按 URL 参数定位，非法值当未传。
	 *
	 * @param Request $request 当前请求
	 * @return int 用户 ID，0 表示未传
	 */
	private function readUserId( Request $request ): int {
		$raw = $request->getQueryString( 'user_id' ) ?? '';
		if ( $raw === '' || ! ctype_digit( $raw ) ) {
			return 0;
		}

		return (int) $raw;
	}
}
