<?php
declare( strict_types=1 );

namespace App\Http;

/**
 * 当前 HTTP 请求的只读快照。
 *
 * 每个请求从 superglobal 重新构造，不跨请求复用；路径用于路由，
 * 业务参数从查询串或请求体读取。
 */
final class Request {
	private readonly string $method;
	private readonly string $path;

	/** @var array<string, mixed> */
	private readonly array $query;

	/** @var array<string, mixed> */
	private readonly array $body;

	/**
	 * @param string $method 请求方法，大写
	 * @param string $path 请求路径
	 * @param array<string, mixed> $query 查询串参数
	 * @param array<string, mixed> $body 请求体参数
	 */
	private function __construct( string $method, string $path, array $query, array $body ) {
		$this->method = $method;
		$this->path   = $path;
		$this->query  = $query;
		$this->body   = $body;
	}

	/**
	 * 从 superglobal 构造请求：parse_url 只取路径，查询串由 $_GET 提供，
	 * 请求体在构造时解析一次并缓存（php://input 只能读一次）。
	 * @return static 由 superglobal 构造的请求快照
	 */
	public static function fromGlobals(): static {
		$path = parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );

		return new static(
			method: strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ),
			path:   is_string( $path ) && $path !== '' ? $path : '/',
			query:  isset( $_GET ) && is_array( $_GET ) ? $_GET : array(),
			body:   static::parseBody( strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ),
		);
	}

	/**
	 * @return string 请求方法，大写
	 */
	public function method(): string {
		return $this->method;
	}

	/**
	 * @return string 请求路径
	 */
	public function path(): string {
		return $this->path;
	}

	/** @return array<string, mixed> */
	public function query(): array {
		return $this->query;
	}

	/**
	 * 读取单个请求头：名称标准化为 HTTP_ 大写下划线形式，如 Authorization。
	 * @param string $name 请求头名称，如 Authorization
	 * @return ?string 请求头值，缺失或非标量返回 null
	 */
	public function header( string $name ): ?string {
		$key = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
		$value = $_SERVER[ $key ] ?? null;

		return is_scalar( $value ) ? (string) $value : null;
	}

	/**
	 * 客户端 IP：Cloudflare 反代时取 CF-Connecting-IP，供限流与日志共用。
	 *
	 * 只有同时带 CF-RAY 才信任该头：未走 Cloudflare 时可伪造它绕过按 IP 计数。
	 * 多 IP 取第一个，非法值回退 REMOTE_ADDR，都没有用 'cli' 保证键稳定。
	 * @return string 客户端 IP，兼容 Cloudflare 反代
	 */
	public static function clientIp(): string {
		$cfIp  = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['CF-Connecting-IP'] ?? null;
		$cfRay = $_SERVER['HTTP_CF_RAY'] ?? $_SERVER['CF-RAY'] ?? null;

		if ( is_string( $cfIp ) && is_string( $cfRay ) ) {
			$ip = trim( explode( ',', $cfIp )[0] );

			if ( filter_var( $ip, FILTER_VALIDATE_IP ) !== false ) {
				return $ip;
			}
		}

		$remote = $_SERVER['REMOTE_ADDR'] ?? '';

		return is_string( $remote ) && $remote !== '' ? $remote : 'cli';
	}

	/**
	 * 读取单个查询串参数：非标量值（如 ?id[]=1）回退默认值，避免数组进入业务层。
	 * @param string $key 查询串键名
	 * @param ?string $default 缺省值
	 * @return ?string 标量查询参数，非标量返回 $default
	 */
	public function queryString( string $key, ?string $default = null ): ?string {
		$value = $this->query[ $key ] ?? $default;

		return is_scalar( $value ) ? (string) $value : $default;
	}

	/**
	 * 读取单个请求体字段：非标量值（嵌套数组等）回退默认值，避免数组进入业务层。
	 * @param string $key 请求体字段名
	 * @param ?string $default 缺省值
	 * @return ?string 标量请求体字段，非标量返回 $default
	 */
	public function body( string $key, ?string $default = null ): ?string {
		$value = $this->body[ $key ] ?? $default;

		return is_scalar( $value ) ? (string) $value : $default;
	}

	/**
	 * 解析请求体，支持 JSON 与表单两种格式。
	 *
	 * Content-Type 含 json 时按 JSON 解码（解码失败或顶层非对象时按空处理，
	 * 缺失字段由各接口的 validate() 兜底）；表单格式 POST 由 PHP 解析进
	 * $_POST，其它方法（PUT/DELETE）的表单体 PHP 不解析，手动 parse_str。
	 *
	 * @param string $method 请求方法
	 * @return array<string, mixed>
	 */
	private static function parseBody( string $method ): array {
		$contentType = strtolower( $_SERVER['CONTENT_TYPE'] ?? '' );

		if ( str_contains( $contentType, 'json' ) ) {
			$raw  = file_get_contents( 'php://input' );
			$data = is_string( $raw ) && $raw !== '' ? json_decode( $raw, true ) : null;

			return is_array( $data ) ? $data : array();
		}

		if ( $method === 'POST' ) {
			return isset( $_POST ) && is_array( $_POST ) ? $_POST : array();
		}

		$raw = file_get_contents( 'php://input' );

		if ( ! is_string( $raw ) || $raw === '' ) {
			return array();
		}

		parse_str( $raw, $data );

		return is_array( $data ) ? $data : array();
	}
}
