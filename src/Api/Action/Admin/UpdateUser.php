<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Api\Action\Admin\ActionApiUserAdmin;
use App\Auth\DeviceBinding;
use App\Http\HttpException;
use App\Http\Request;
use App\Service\UserService;
use App\Verification\AuthCodePolicy;

/**
 * POST /api/action/admin/update-user
 *
 * 更新用户：请求体 { user: { ID, user_email, display_name, password, role, meta } }。
 * 权限由管理员动作基类裁决；validate 校验必填、邮箱格式与角色声明，
 * 目标存在性、邮箱与角色由 UserService 写入时裁决；改邮箱时由 execute 编排
 * DeviceBinding 同步 wnd_auths 绑定行。登录名不可改。
 */
final class UpdateUser extends ActionApiUserAdmin {
	/** @var array<int, string> 可更新的用户列，登录名不在其中 */
	private const WRITABLE_FIELDS = array( 'user_url', 'display_name', 'user_nicename', 'password', 'meta' );

	/** @var int 目标用户 ID */
	private int $id = 0;

	/** @var array<string, mixed> 待更新字段，交 UserService */
	private array $data = array();

	/**
	 * 解析并校验用户字段，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段不合法抛 400 / 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$fields = $this->getUserFields( $request );
		$id     = $this->getUserId( $fields );
		if ( $id <= 0 ) {
			throw HttpException::validationError( array( 'user' => 'user.ID is required' ) );
		}

		$this->id = $id;
		$data = array();
		if ( array_key_exists( 'user_email', $fields ) ) {
			$data['user_email'] = $this->getEmailField( $fields );
		}
		if ( array_key_exists( 'role', $fields ) ) {
			$data['role'] = $this->getRoleField( $fields, '' );
		}
		foreach ( static::WRITABLE_FIELDS as $field ) {
			if ( array_key_exists( $field, $fields ) ) {
				$data[ $field ] = $fields[ $field ];
			}
		}

		$this->data = $data;
	}

	/**
	 * 更新用户，并在改邮箱后同步设备绑定记录。
	 * 绑定同步放在 Action 而非 UserService：Service 只负责 users 核心列与 usermeta，
	 * wnd_auths 属 Auth 域，由本动作在写主表前取旧邮箱、写主表成功后交 DeviceBinding 同步。
	 * @return array<string, mixed> 用户 ID
	 */
	#[\Override]
	protected function execute(): array {
		$hasEmail = array_key_exists( 'user_email', $this->data );
		// 旧邮箱须在 UserService 写主表前读取，写后 users.user_email 已是新值；供下方删除旧绑定行使用。
		$oldEmail = $hasEmail ? DeviceBinding::getBoundDevice( $this->id, AuthCodePolicy::EMAIL ) : '';

		// 主表更新与邮箱绑定同步在同一事务里，任一步失败都不留两表漂移的绑定状态。
		$GLOBALS['wpdb']->medoo()->transaction( function () use ( $hasEmail, $oldEmail ): void {
			( new UserService() )->update( $this->id, $this->data );
			// 仅提交邮箱时同步绑定；只改其它字段不触碰 wnd_auths 现有行，避免误触发解绑。
			if ( $hasEmail ) {
				DeviceBinding::updateEmailBinding( $this->id, $oldEmail, (string) $this->data['user_email'] );
			}
		} );

		return array( 'ID' => $this->id );
	}
}
