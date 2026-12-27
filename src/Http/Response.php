<?php
declare( strict_types=1 );

namespace App\Http;

/**
 * HTTP 响应封装，支持两种输出形态：
 *
 * - JSON 信封：status / data / msg（错误附 error），由 json() / error() 构造；
 * - 原始正文：由 raw() 构造，调用方指定 Content-Type，正文直接输出，不套信封。
 *
 * JSON 形态把请求统计挂到 meta 字段；原始正文形态改以 X-Meta-* 响应头输出，
 * 避免破坏文本、图片等正文格式。send() 负责一次性输出状态码、响应头和正文。
 */
final class Response {
	private const SUCCESS_MSG = 'success';

	private readonly int $status;

	/** @var array<string, mixed> */
	private readonly array $payload;

	/** @var array<string, string> */
	private readonly array $headers;

	/** 非 null 时直接输出该正文；null 表示把 payload 编码为 JSON。 */
	private readonly ?string $body;

	/**
	 * @param int $status HTTP 状态码
	 * @param array<string, mixed> $payload 响应信封字段
	 * @param array<string, string> $headers 响应头
	 * @param ?string $body 原始正文，仅 raw() 使用
	 */
	private function __construct( int $status, array $payload, array $headers, ?string $body = null ) {
		$this->status  = $status;
		$this->payload = $payload;
		$this->headers = $headers;
		$this->body    = $body;
	}

	/**
	 * @return int HTTP 状态码
	 */
	public function getStatus(): int {
		return $this->status;
	}

	/**
	 * 构造成功响应：msg 固定为 success，业务数据放在 data。
	 * @param mixed $data 响应数据
	 * @param int $status HTTP 状态码
	 * @return static 当前响应实例
	 */
	public static function json( mixed $data, int $status = 200 ): static {
		return static::envelope( $status, $data, static::SUCCESS_MSG );
	}

	/**
	 * 构造错误响应：data 为 null，msg 为错误提示，error 保留错误码与提示。
	 *
	 * 字段级校验错误由 HttpException::toResponse() 经 withFieldErrors() 附加。
	 *
	 * @param string $code 对外错误码
	 * @param string $message 错误描述
	 * @param int $status HTTP 状态码
	 * @return static 当前响应实例
	 */
	public static function error( string $code, string $message, int $status ): static {
		$error = array(
			'code'    => $code,
			'message' => $message,
		);

		return static::envelope( $status, null, $message, $error );
	}

	/**
	 * 以不可变方式把字段级校验错误附加到 error.errors，供表单定位到具体输入。
	 *
	 * 仅用于错误响应。
	 *
	 * @param array<string, string> $fieldErrors 字段名到错误消息
	 * @return static 当前响应实例
	 */
	public function withFieldErrors( array $fieldErrors ): static {
		$payload                    = $this->payload;
		$payload['error']['errors'] = $fieldErrors;

		return new static( $this->status, $payload, $this->headers );
	}

	/**
	 * 构造原始正文响应：由调用方决定 Content-Type，适用于纯文本、XML、图片二进制等。
	 *
	 * 正文可以是字符串或二进制数据，不经过 JSON 编码，也不套 status/data/msg 信封。
	 * @param string $body 响应正文
	 * @param string $contentType 响应内容类型
	 * @param int $status HTTP 状态码
	 * @return static 当前响应实例
	 */
	public static function raw( string $body, string $contentType = 'text/plain; charset=utf-8', int $status = 200 ): static {
		return new static( $status, array(), array( 'Content-Type' => $contentType ), $body );
	}

	/**
	 * 组装统一 JSON 信封；JSON_THROW_ON_ERROR 让编码失败直接抛异常，由上层统一转 500。
	 *
	 * @param int $status HTTP 状态码
	 * @param mixed $data 响应数据
	 * @param string $msg 响应提示语
	 * @param array<string, mixed>|null $error 错误详情，成功响应为 null
	 * @return static 当前响应实例
	 */
	private static function envelope( int $status, mixed $data, string $msg, ?array $error = null ): static {
		$payload = array(
			'status' => $status,
			'data'   => $data,
			'msg'    => $msg,
		);

		if ( $error !== null ) {
			$payload['error'] = $error;
		}

		return new static( $status, $payload, array( 'Content-Type' => 'application/json; charset=utf-8' ) );
	}

	/**
	 * 以不可变方式附加本次请求的统计信息。
	 *
	 * 原始正文不能塞进 meta 字段，改以响应头输出，保证正文格式不被破坏。
	 *
	 * @param array<string, mixed> $meta 本次请求的统计信息
	 * @return static 当前响应实例
	 */
	public function withMeta( array $meta ): static {
		if ( $this->body !== null ) {
			$headers = $this->headers;

			foreach ( $meta as $key => $value ) {
				$headerValue = is_scalar( $value )
					? (string) $value
					: json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
				$headers[ 'X-Meta-' . ucfirst( (string) $key ) ] = $headerValue;
			}

			return new static( $this->status, $this->payload, $headers, $this->body );
		}

		$payload         = $this->payload;
		$payload['meta'] = $meta;

		return new static( $this->status, $payload, $this->headers );
	}

	/**
	 * 以不可变方式返回带新响应头的对象，避免修改已构造好的响应。
	 * @param string $name 头名称
	 * @param string $value 头值
	 * @return static 当前响应实例
	 */
	public function withHeader( string $name, string $value ): static {
		$headers          = $this->headers;
		$headers[ $name ] = $value;

		return new static( $this->status, $this->payload, $headers, $this->body );
	}

	/**
	 * 输出状态码、响应头与正文；worker 模式下每轮请求都会调用一次。
	 * @return void 无返回值，直接输出状态码、响应头与正文
	 */
	public function send(): void {
		http_response_code( $this->status );

		foreach ( $this->headers as $name => $value ) {
			header( $name . ': ' . $value, true );
		}

		// 原始正文（文本或二进制）直接输出，不经过 JSON 编码。
		if ( $this->body !== null ) {
			echo $this->body;
			return;
		}

		echo json_encode(
			$this->payload,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
	}
}
