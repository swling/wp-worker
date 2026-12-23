<?php
declare( strict_types=1 );

namespace App\Service;

use InvalidArgumentException;

/**
 * 服务层业务异常：携带对外错误码、期望 HTTP 状态与字段错误，由动作层统一转译。
 *
 * 用于同一动作可能对应多种业务裁决的场景，例如用户新建时登录名与邮箱冲突、
 * 更新时目标不存在与邮箱冲突。Action 无需重复查库即可保留错误码区分。
 */
final class ServiceException extends InvalidArgumentException {
	/** 对外错误码 */
	public readonly string $errorCode;

	/** 期望的 HTTP 状态码，默认 400 */
	public readonly int $status;

	/** @var array<string, string> 字段名到错误消息，仅 422 校验错误填充 */
	public readonly array $errors;

	/**
	 * @param string                $errorCode 对外错误码
	 * @param string                $message   英文错误描述
	 * @param int                   $status    期望的 HTTP 状态码
	 * @param array<string, string> $errors    字段名到错误消息
	 */
	public function __construct(
		string $errorCode,
		string $message,
		int $status = 400,
		array $errors = array()
	) {
		$this->errorCode = $errorCode;
		$this->status    = $status;
		$this->errors    = $errors;

		parent::__construct( $message );
	}
}
