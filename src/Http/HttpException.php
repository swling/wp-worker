<?php
declare( strict_types=1 );

namespace App\Http;

use RuntimeException;
use Throwable;

/**
 * 预期内的 HTTP 错误。
 *
 * 校验失败、权限不足、资源不存在等需要立即终止的场景抛出本异常；
 * Router 统一捕获并转成 Response::error()，不会进入 500 兜底流程。
 */
final class HttpException extends RuntimeException {
	public readonly int $status;
	public readonly string $errorCode;

	/** @var array<string, string> */
	public readonly array $headers;

	/**
	 * @param int $status HTTP 状态码
	 * @param string $errorCode 对外错误码
	 * @param string $message 错误描述
	 * @param array<string, string> $headers 随错误响应输出的响应头
	 * @param ?Throwable $previous 上游异常
	 */
	public function __construct(
		int $status,
		string $errorCode,
		string $message,
		array $headers = array(),
		?Throwable $previous = null,
	) {
		$this->status    = $status;
		$this->errorCode = $errorCode;
		$this->headers   = $headers;

		// 内置 $code 固定为 0：业务错误码用字符串 $errorCode 表达。
		parent::__construct( $message, 0, $previous );
	}

	/**
	 * 参数错误：400。
	 * @param string $errorCode 对外错误码
	 * @param string $message 错误描述
	 * @return static 400 异常实例
	 */
	public static function badRequest( string $errorCode, string $message ): static {
		return new static( 400, $errorCode, $message );
	}

	/**
	 * 未认证：401。
	 * @param string $errorCode 对外错误码
	 * @param string $message 错误描述
	 * @return static 401 异常实例
	 */
	public static function unauthorized( string $errorCode, string $message ): static {
		return new static( 401, $errorCode, $message );
	}

	/**
	 * 已认证但无权限：403。
	 * @param string $errorCode 对外错误码
	 * @param string $message 错误描述
	 * @return static 403 异常实例
	 */
	public static function forbidden( string $errorCode, string $message ): static {
		return new static( 403, $errorCode, $message );
	}

	/**
	 * 资源不存在：404。
	 * @param string $errorCode 对外错误码
	 * @param string $message 错误描述
	 * @return static 404 异常实例
	 */
	public static function notFound( string $errorCode, string $message ): static {
		return new static( 404, $errorCode, $message );
	}

	/**
	 * 请求过于频繁：429，携带 Retry-After 提示客户端重试间隔。
	 * @param int $retryAfter 重试等待秒数
	 * @return static 429 异常实例
	 */
	public static function tooManyRequests( int $retryAfter ): static {
		return new static(
			429,
			'rate_limited',
			'请求过于频繁，请稍后重试',
			array( 'Retry-After' => (string) $retryAfter )
		);
	}

	/**
	 * 请求方法不被允许：405，并自动带上 Allow 响应头。
	 *
	 * @param array<int, string> $methods
	 * @return static 405 异常实例
	 */
	public static function methodNotAllowed( array $methods ): static {
		return new static(
			405,
			'method_not_allowed',
			'请求方法不被允许',
			array( 'Allow' => implode( ', ', $methods ) )
		);
	}
}
