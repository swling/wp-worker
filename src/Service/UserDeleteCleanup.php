<?php
declare( strict_types=1 );

namespace App\Service;

use App\Auth\DeviceBinding;
use App\DB\Table\UserMeta;
use App\DB\Table\Users;
use App\DB\Table\WndUsers;

/**
 * 用户及其归属数据的删除收口：账户统计、用户 meta 与设备绑定。
 * 对外只提供 cleanup() 一个入口，由 UserService::delete() 在事务内调用，不自开事务。
 * 文章、交易流水、站内信、附件与评论按既有口径保留供留痕追溯，不属本类清理范围。
 */
final class UserDeleteCleanup {
	/**
	 * 删除用户的全部归属数据及 users 行，返回主表受影响行数。
	 * 绑定表写库收口在 DeviceBinding：wnd_auths 以 (type, identifier) 唯一，
	 * 残留行会阻止同一邮箱、手机或第三方账号重新注册，故必须与主表同事务清掉。
	 * 主表最后删除，让后续新增归属表时只需追加在 users 删除之前。
	 *
	 * @param int $userId 待删除用户 ID，用于定位各归属表及返回主表受影响行数
	 * @return int users 表受影响行数，供 UserService::delete() 返回给调用方
	 */
	public function cleanup( int $userId ): int {
		( new WndUsers() )->delete( array( 'user_id' => $userId ) );
		( new UserMeta() )->delete( array( 'user_id' => $userId ) );
		DeviceBinding::deleteUserBindings( $userId );

		return ( new Users() )->delete( array( 'ID' => $userId ) );
	}
}
