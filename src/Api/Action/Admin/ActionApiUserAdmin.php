<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Api\ActionApiAdmin;
use App\Auth\CapabilityMap;
use App\Http\HttpException;
use App\Http\Request;
use App\Service\UserFields;

/**
 * 用户管理写动作基类：只承载用户管理动作共用的 user 请求分区与字段读取。
 *
 * 与 App\Api\ActionApiUser（投稿用户动作）不同，这里管理的是用户实体，统一要求管理员。
 * 管理员身份由 ActionApiAdmin 裁决；存在性与唯一性由 UserService 在写入时裁决，
 * 邮箱格式与角色声明由本基类的字段读取方法裁决。
 */
abstract class ActionApiUserAdmin extends ActionApiAdmin {
	/** 已解析的 user 分区，一次请求内复用。 */
	private ?array $userFields = null;

	/**
	 * 取请求体的 user 分区。
	 *
	 * @param Request $request 当前请求
	 * @return array<string, mixed> user 分区
	 */
	protected function getUserFields( Request $request ): array {
		if ( $this->userFields === null ) {
			$body = $request->getBodyData();

			$this->userFields = isset( $body['user'] ) && is_array( $body['user'] ) ? $body['user'] : array();
		}

		return $this->userFields;
	}

	/**
	 * 取 user 分区里的用户 ID。
	 *
	 * @param array<string, mixed> $fields user 分区
	 * @return int 用户 ID，未提供或非法为 0
	 */
	protected function getUserId( array $fields ): int {
		$raw = $fields['ID'] ?? $fields['id'] ?? null;

		return is_numeric( $raw ) && (int) $raw > 0 ? (int) $raw : 0;
	}

	/**
	 * 取 user 分区里的字符串字段。
	 *
	 * @param array<string, mixed> $fields user 分区
	 * @param string $key 字段名
	 * @return string 去空白后的值
	 */
	protected function getTextField( array $fields, string $key ): string {
		return isset( $fields[ $key ] ) && is_string( $fields[ $key ] ) ? trim( $fields[ $key ] ) : '';
	}

	/**
	 * 取用户邮箱，格式非法返回 422；唯一性由 UserService 裁决。
	 *
	 * @param array<string, mixed> $fields user 分区
	 * @return string 供写库与绑定同步使用的小写邮箱，未填写返回空串
	 */
	protected function getEmailField( array $fields ): string {
		// 在字段解析阶段转小写，与 wnd_auths 绑定键及 users.user_email 取同一口径，避免大写邮箱产生重复绑定行。
		$email = UserFields::normalizeEmail( $this->getTextField( $fields, 'user_email' ) );
		if ( $email !== '' && ( strlen( $email ) > UserFields::EMAIL_MAX_LENGTH || filter_var( $email, FILTER_VALIDATE_EMAIL ) === false ) ) {
			throw HttpException::validationError( array( 'user_email' => 'Invalid email' ) );
		}

		return $email;
	}

	/**
	 * 取已声明的角色名，未知角色返回 400。
	 *
	 * @param array<string, mixed> $fields user 分区
	 * @param string $default 未传角色时使用的默认值
	 * @return string 角色名
	 */
	protected function getRoleField( array $fields, string $default ): string {
		if ( ! array_key_exists( 'role', $fields ) ) {
			return $default;
		}

		$role = $this->getTextField( $fields, 'role' );
		if ( ! CapabilityMap::hasRole( $role ) ) {
			throw HttpException::badRequest( 'unknown_role', 'Unknown role' );
		}

		return $role;
	}
}
