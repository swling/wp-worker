<?php
declare( strict_types=1 );

namespace App\Api;

use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;

/**
 * 非标准响应 API 基类，对应 wnd-frontend 的 Wnd_Endpoint。
 *
 * Query / Action 统一输出 status / data / msg 的 JSON 信封；Endpoint 面向
 * 纯文本、页面片段、第三方回调等场景：子类用短标记声明 $contentType，由本类
 * 统一映射成 MIME 并补 charset，do() 返回要输出的正文，不再套 JSON 信封。
 *
 * 预期业务错误仍抛 HttpException，由 Router 转成统一的 JSON 错误响应。
 */
abstract class EndpointApi extends BaseApi {
	/**
	 * 响应类型短标记，由子类覆盖；取值见 CONTENT_TYPE_MAP 的键。
	 */
	protected string $contentType = 'text';

	/**
	 * 编排解析与输出：对齐插件 Wnd_Endpoint 的 parse_data + do() 语义，
	 * 字段落到属性，do() 无参读属性产出正文。
	 * @param Request $request 当前请求
	 * @return mixed 交给 respond() 输出
	 */
	#[\Override]
	final protected function process( Request $request ): mixed {
		$this->parseData( $request );

		return $this->do();
	}

	/**
	 * 解析请求字段写入类属性，只做赋值不输出。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	abstract protected function parseData( Request $request ): void;

	/**
	 * 产出响应正文，无参读属性。
	 * @return mixed 正文（由 respond() 声明类型）
	 */
	abstract protected function do(): mixed;

	/** @var array<string, string> 短标记到 MIME 的映射 */
	protected const CONTENT_TYPE_MAP = array(
		'text'   => 'text/plain',
		'html'   => 'text/html',
		'json'   => 'application/json',
		'xml'    => 'application/xml',
		'script' => 'application/javascript',
	);

	/**
	 * 按短标记解析出完整 MIME，与 Wnd_Endpoint::set_content_type() 一致。
	 *
	 * @param string $contentType 响应类型短标记
	 * @return string 带 charset 的完整 MIME
	 */
	protected function resolveContentType( string $contentType ): string {
		$mime = static::CONTENT_TYPE_MAP[ $contentType ] ?? static::CONTENT_TYPE_MAP['text'];

		return $mime . '; charset=utf-8';
	}

	/**
	 * @param mixed $data 响应数据
	 * @return Response 由子类声明类型的原始响应
	 */
	#[\Override]
	protected function respond( mixed $data ): Response {
		if ( ! is_string( $data ) ) {
			throw HttpException::internal( 'invalid_endpoint_body', 'EndpointApi::do() 必须返回字符串正文' );
		}

		return Response::raw( $data, $this->resolveContentType( $this->contentType ) );
	}
}
