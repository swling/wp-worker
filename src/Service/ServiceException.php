<?php
declare( strict_types=1 );

namespace App\Service;

use InvalidArgumentException;

/**
 * 服务层业务异常：携带对外错误码，由动作层统一转成 400。
 *
 * 用于同一动作可能对应多种业务裁决的场景，例如用户新建时登录名与邮箱冲突、
 * 更新时目标不存在与邮箱冲突。Action 无需重复查库即可保留错误码区分。
 */
final class ServiceException extends InvalidArgumentException {
	/** 对外错误码 */
	public readonly string $errorCode;

	/**
	 * @param string $errorCode 对外错误码
	 * @param string $message   英文错误描述
	 */
	public function __construct( string $errorCode, string $message ) {
		$this->errorCode = $errorCode;
		parent::__construct( $message );
	}
}
