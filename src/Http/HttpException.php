<?php
declare( strict_types=1 );

namespace App\Http;

use Exception;

/**
 * 预期内的 HTTP 错误。
 *
 * 校验失败、权限不足、资源不存在等需要立即终止的场景抛出本异常；
 * Router 统一捕获并调用 toResponse() 转成错误响应，不会进入 500 兜底流程。
 */
final class HttpException extends Exception {
	public readonly int $status;
	public readonly string $errorCode;

	/** @var array<string, string> 随错误响应输出的响应头，仅 405/429 工厂填充 */
	public array $headers = array();

	/** @var array<string, string> 字段名到错误消息，仅校验类错误填充，输出到 error.errors */
	public array $errors = array();

	/**
	 * @param int $status HTTP 状态码
	 * @param string $errorCode 对外错误码
	 * @param string $message 错误描述
	 */
	public function __construct( int $status, string $errorCode, string $message ) {
		$this->status    = $status;
		$this->errorCode = $errorCode;

		parent::__construct( $message );
	}

	/**
	 * 字段校验失败：422，携带按字段的错误消息，供表单定位到具体输入。
	 *
	 * 请求格式合法但字段值不满足语义校验时使用，与参数错误 400 区分。
	 *
	 * @param array<string, string> $errors 字段名到错误消息
	 * @param string $message 总体错误描述
	 * @return static 422 异常实例
	 */
	public static function validationError( array $errors, string $message = 'Data validation failed' ): static {
		$exception         = new static( 422, 'validation_failed', $message );
		$exception->errors = $errors;

		return $exception;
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
		$exception          = new static( 429, 'rate_limited', 'Too many requests, please retry later' );
		$exception->headers = array( 'Retry-After' => (string) $retryAfter );

		return $exception;
	}

	/**
	 * 请求方法不被允许：405，并自动带上 Allow 响应头。
	 *
	 * @param array<int, string> $methods
	 * @return static 405 异常实例
	 */
	public static function methodNotAllowed( array $methods ): static {
		$exception          = new static( 405, 'method_not_allowed', 'Method not allowed' );
		$exception->headers = array( 'Allow' => implode( ', ', $methods ) );

		return $exception;
	}

	/**
	 * 服务器内部错误：500。模块模板缺失、类名非法等后端配置问题使用。
	 * @param string $errorCode 对外错误码
	 * @param string $message 错误描述
	 * @return static 500 异常实例
	 */
	public static function internal( string $errorCode, string $message ): static {
		return new static( 500, $errorCode, $message );
	}

	/**
	 * 转成统一错误响应：状态码、错误码与消息，按需附加字段级错误与响应头。
	 * @return Response 由本异常构造的错误响应
	 */
	public function toResponse(): Response {
		$response = Response::error( $this->errorCode, $this->getMessage(), $this->status );

		if ( $this->errors !== array() ) {
			$response = $response->withFieldErrors( $this->errors );
		}

		foreach ( $this->headers as $name => $value ) {
			$response = $response->withHeader( $name, $value );
		}

		return $response;
	}
}
