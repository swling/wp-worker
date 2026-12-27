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
	public function getMethod(): string {
		return $this->method;
	}

	/**
	 * @return string 请求路径
	 */
	public function getPath(): string {
		return $this->path;
	}

	/** @return array<string, mixed> */
	public function getQuery(): array {
		return $this->query;
	}

	/**
	 * 读取单个请求头：名称标准化为 HTTP_ 大写下划线形式，如 Authorization。
	 * @param string $name 请求头名称，如 Authorization
	 * @return ?string 请求头值，缺失或非标量返回 null
	 */
	public function getHeader( string $name ): ?string {
		$key   = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
		$value = $_SERVER[ $key ] ?? null;

		return is_scalar( $value ) ? (string) $value : null;
	}

	/**
	 * 是否 HTTPS 请求：X-Forwarded-Proto 取最右侧值（最近一跳反代追加），
	 * 再看 HTTPS 服务器变量；最右侧优先可避免客户端伪造首段值。
	 * @return bool https 请求返回 true
	 */
	public function isSecure(): bool {
		$forwarded = $this->getHeader( 'X-Forwarded-Proto' );
		if ( $forwarded !== null && $forwarded !== '' ) {
			$parts = array_map( 'trim', explode( ',', $forwarded ) );

			return strtolower( (string) end( $parts ) ) === 'https';
		}

		$https = $_SERVER['HTTPS'] ?? '';

		return is_scalar( $https ) && strtolower( (string) $https ) !== '' && strtolower( (string) $https ) !== 'off';
	}

	/**
	 * 浏览器请求是否来自本站：POST 用它挡跨站表单与脚本。
	 * 没有 Origin / Referer 的服务器客户端视为可信；两者都有时以 Origin 为准。
	 * @return bool 来源缺失、同源或非浏览器请求返回 true
	 */
	public function isSameOrigin(): bool {
		$source = $this->getHeader( 'Origin' );
		if ( $source === null || $source === '' ) {
			$source = $this->getHeader( 'Referer' );
		}
		if ( $source === null || $source === '' ) {
			return true;
		}

		$origin = parse_url( $source );
		$host   = parse_url( '//' . ( $_SERVER['HTTP_HOST'] ?? '' ) );
		if ( ! is_array( $origin ) || ! is_array( $host ) ) {
			return false;
		}

		$originHost = strtolower( (string) ( $origin['host'] ?? '' ) );
		$localHost  = strtolower( (string) ( $host['host'] ?? '' ) );
		if ( $originHost === '' || $localHost === '' || $originHost !== $localHost ) {
			return false;
		}

		$originScheme = strtolower( (string) ( $origin['scheme'] ?? '' ) );
		if ( $originScheme !== '' && $originScheme !== ( $this->isSecure() ? 'https' : 'http' ) ) {
			return false;
		}

		$originPort = (int) ( $origin['port'] ?? ( $originScheme === 'https' ? 443 : 80 ) );
		$localPort  = (int) ( $host['port'] ?? ( $this->isSecure() ? 443 : 80 ) );

		return $originPort === $localPort;
	}

	/**
	 * 读取单个 cookie：非标量返回 null。
	 * @param string $name cookie 名称
	 * @return ?string cookie 值，缺失或非标量返回 null
	 */
	public function getCookie( string $name ): ?string {
		$value = $_COOKIE[ $name ] ?? null;

		return is_scalar( $value ) ? (string) $value : null;
	}

	/**
	 * 客户端 IP：Cloudflare 反代时取 CF-Connecting-IP，供限流与日志共用。
	 *
	 * 只有同时带 CF-RAY 才信任该头：未走 Cloudflare 时可伪造它绕过按 IP 计数。
	 * 多 IP 取第一个，非法值回退 REMOTE_ADDR，都没有用 'cli' 保证键稳定。
	 * @return string 客户端 IP，兼容 Cloudflare 反代
	 */
	public static function getClientIp(): string {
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
	public function getQueryString( string $key, ?string $default = null ): ?string {
		$value = $this->query[ $key ] ?? $default;

		return is_scalar( $value ) ? (string) $value : $default;
	}

	/**
	 * 读取单个请求体字段：非标量值（嵌套数组等）回退默认值，避免数组进入业务层。
	 * @param string $key 请求体字段名
	 * @param ?string $default 缺省值
	 * @return ?string 标量请求体字段，非标量返回 $default
	 */
	public function getBody( string $key, ?string $default = null ): ?string {
		$value = $this->body[ $key ] ?? $default;

		return is_scalar( $value ) ? (string) $value : $default;
	}

	/**
	 * 读取整个请求体，含数组等嵌套结构（如 meta、terms）。
	 *
	 * getBody() 仅取标量、非标量回退默认值；需要嵌套字段时由本访问器取出整包，
	 * 与 getQuery() 取整包查询参数对称。返回内部数组的只读快照。
	 *
	 * @return array<string, mixed> 解析后的请求体
	 */
	public function getBodyData(): array {
		return $this->body;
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
