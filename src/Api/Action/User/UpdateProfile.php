<?php
declare( strict_types=1 );

namespace App\Api\Action\User;

use App\Api\ActionApiUser;
use App\Http\HttpException;
use App\Http\Request;
use App\Service\ServiceException;
use App\Service\UserService;
use function wkr_update_user_meta;

/**
 * POST /api/action/user/update-profile
 *
 * 登录用户更新自己的资料：{ user: { display_name, user_url, description } }。
 * 核心字段交 UserService 写入，简介走 user meta；头像由上传组件签名时自动归属，不在此处理。
 * 目标固定为当前用户，不读 ID。
 */
final class UpdateProfile extends ActionApiUser {
	/** @var int 当前用户 ID */
	private int $userId = 0;

	/** @var array<string, string> 待更新核心字段 */
	private array $coreData = array();

	/** @var array<string, mixed> 待更新 user meta */
	private array $metaData = array();

	/**
	 * 解析请求体 user 分区，只取白名单字段。
	 * @param Request $request 当前请求
	 * @return void 未登录抛 401
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		if ( $this->currentUser === null ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
		$this->userId = $this->currentUser->id;

		$body   = $request->getBodyData();
		$fields = isset( $body['user'] ) && is_array( $body['user'] ) ? $body['user'] : array();

		foreach ( array( 'display_name', 'user_url' ) as $key ) {
			if ( ! array_key_exists( $key, $fields ) ) {
				continue;
			}
			$this->coreData[ $key ] = is_string( $fields[ $key ] ) ? trim( $fields[ $key ] ) : '';
		}

		if ( array_key_exists( 'description', $fields ) ) {
			$this->metaData['description'] = is_string( $fields['description'] ) ? trim( $fields['description'] ) : '';
		}
	}

	/**
	 * 写入核心字段与 user meta。
	 * @return array<string, mixed> 用户 ID
	 */
	#[\Override]
	protected function execute(): array {
		try {
			if ( $this->coreData !== array() ) {
				( new UserService() )->update( $this->userId, $this->coreData );
			}
		} catch ( ServiceException $e ) {
			throw HttpException::badRequest( $e->errorCode, $e->getMessage() );
		}

		foreach ( $this->metaData as $key => $value ) {
			wkr_update_user_meta( $this->userId, $key, $value );
		}

		return array( 'ID' => $this->userId );
	}
}
