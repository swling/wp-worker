<?php
declare( strict_types=1 );

namespace App\Http;

/**
 * 当前 HTTP 请求的只读快照。
 *
 * 每个请求从 superglobal 重新构造，不跨请求复用；路径用于路由，业务参数统一从查询串读取。
 */
final class Request {
	private readonly string $method;
	private readonly string $path;

	/** @var array<string, mixed> */
	private readonly array $query;

	/** @param array<string, mixed> $query */
	private function __construct( string $method, string $path, array $query ) {
		$this->method = $method;
		$this->path   = $path;
		$this->query  = $query;
	}

	/**
	 * 从 superglobal 构造请求：parse_url 只取路径，查询串由 $_GET 提供。
	 */
	public static function fromGlobals(): static {
		$path = parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );

		return new static(
			method: strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ),
			path:   is_string( $path ) && $path !== '' ? $path : '/',
			query:  isset( $_GET ) && is_array( $_GET ) ? $_GET : array(),
		);
	}

	public function method(): string {
		return $this->method;
	}

	public function path(): string {
		return $this->path;
	}

	/** @return array<string, mixed> */
	public function query(): array {
		return $this->query;
	}

	/**
	 * 读取单个查询串参数：非标量值（如 ?id[]=1）回退默认值，避免数组进入业务层。
	 */
	public function queryString( string $key, ?string $default = null ): ?string {
		$value = $this->query[ $key ] ?? $default;

		return is_scalar( $value ) ? (string) $value : $default;
	}
}
