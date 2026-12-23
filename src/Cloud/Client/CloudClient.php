<?php
declare( strict_types=1 );

namespace App\Cloud\Client;

use App\Http\HttpClient;
use Exception;

/**
 * 云平台产品签名助手基类：移植自 wnd-frontend 的 Wnd\Component\CloudClient\CloudClient。
 *
 * 只负责请求参数装配、鉴权签名与响应校验，传输交给项目 HttpClient；
 * 各云厂商的签名与响应格式由子类实现，业务服务不感知签名细节。
 */
abstract class CloudClient {
	/** @var string AccessKey ID */
	protected string $secretId;

	/** @var string AccessKey Secret */
	protected string $secretKey;

	/** @var int|string 请求时间戳（阿里云 RPC / 腾讯云用秒级整数，百度 BCE 用 UTC 时间串） */
	protected int|string $timestamp;

	/** @var string HTTP 方法 */
	protected string $method = 'POST';

	/** @var string 请求地址 */
	protected string $url = '';

	/** @var int 超时秒数 */
	protected int $timeout = 10;

	/** @var string 请求主机名 */
	protected string $host = '';

	/** @var string 请求路径 */
	protected string $path = '';

	/** @var string 查询串 */
	protected string $queryString = '';

	/** @var array<string, mixed> 请求头 */
	protected array $headers = array();

	/** @var array<string, mixed>|string 请求体 */
	protected array|string $body = array();

	/** @var array{status: int, body: string, headers: array<int, string>} HTTP 响应 */
	protected array $response = array();

	/**
	 * @param string $secretId  AccessKey ID
	 * @param string $secretKey AccessKey Secret
	 */
	public function __construct( string $secretId, string $secretKey ) {
		$this->secretId  = $secretId;
		$this->secretKey = $secretKey;
		$this->timestamp = time();
	}

	/**
	 * 发起一次签名请求并返回解码后的业务响应。
	 *
	 * @param string $url  请求地址
	 * @param array<string, mixed> $args method / headers / body / timeout
	 * @return array<string, mixed> 解码后的响应数组
	 * @throws Exception 传输失败、响应异常或业务返回错误时抛出
	 */
	public function request( string $url, array $args ): array {
		$this->buildRequestParams( $url, $args );
		$this->executeRequest();

		return $this->handleResponse();
	}

	/**
	 * 构建完整请求参数并生成鉴权头。
	 * @param string $url  请求地址
	 * @param array<string, mixed> $args 请求选项
	 * @return void 无返回值
	 */
	private function buildRequestParams( string $url, array $args ): void {
		$defaults = array(
			'method'  => 'POST',
			'headers' => array(),
			'body'    => array(),
			'timeout' => 10,
		);
		$args     = array_merge( $defaults, $args );

		$parsedUrl         = parse_url( $url );
		$this->url         = $url;
		$this->host        = is_array( $parsedUrl ) ? (string) ( $parsedUrl['host'] ?? '' ) : '';
		$this->path        = is_array( $parsedUrl ) ? (string) ( $parsedUrl['path'] ?? '' ) : '';
		$this->queryString = is_array( $parsedUrl ) ? (string) ( $parsedUrl['query'] ?? '' ) : '';

		$this->method                   = strtoupper( (string) $args['method'] );
		$this->timeout                  = (int) $args['timeout'];
		$this->body                     = $args['body'];
		$this->headers                  = is_array( $args['headers'] ) ? $args['headers'] : array();
		$this->headers['Host']          = $this->host;
		$this->headers['Authorization'] = $this->generateAuthorization();
	}

	/**
	 * 生成 Authorization 请求头；签名放在 body 的服务可返回空串。
	 * @return string Authorization 值
	 */
	abstract protected function generateAuthorization(): string;

	/**
	 * 执行 HTTP 请求；子类可覆盖以在发送前加工请求体。
	 * @return array{status: int, body: string, headers: array<int, string>} 原始响应
	 * @throws Exception 传输失败或非 2xx 状态码
	 */
	protected function executeRequest(): array {
		$response = HttpClient::request(
			$this->method,
			$this->url,
			array(
				'headers' => $this->headers,
				'body'    => is_string( $this->body ) ? $this->body : '',
				'timeout' => $this->timeout,
			)
		);

		if ( $response['status'] < 200 || $response['status'] >= 300 ) {
			throw new Exception( 'Cloud API request failed with status ' . $response['status'] );
		}

		$this->response = $response;

		return $response;
	}

	/**
	 * 解析响应结果并交子类校验业务错误。
	 * @return array<string, mixed> 解码后的响应数组
	 * @throws Exception 响应不是合法 JSON 或业务返回错误
	 */
	protected function handleResponse(): array {
		$decoded = json_decode( $this->response['body'], true );
		if ( ! is_array( $decoded ) ) {
			throw new Exception( 'Invalid cloud API response' );
		}

		static::checkResponse( $decoded );

		return $decoded;
	}

	/**
	 * 根据响应数据核查业务错误，失败时抛异常。
	 * @param array<string, mixed> $responseBody 解码后的响应
	 * @return void 无返回值
	 * @throws Exception 业务返回错误时抛出
	 */
	abstract protected static function checkResponse( array $responseBody ): void;
}
