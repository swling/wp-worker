<?php
declare( strict_types=1 );

namespace App\Api;

use App\Http\Response;
use UnexpectedValueException;

/**
 * 非标准响应 API 基类，对应 wnd-frontend 的 Wnd_Endpoint。
 *
 * Query / Action 统一输出 status / data / msg 的 JSON 信封；Endpoint 面向
 * 纯文本、页面片段、第三方回调等场景：子类声明 $contentType 决定响应类型，
 * execute() 返回要输出的正文，不再套 JSON 信封。
 *
 * 预期业务错误仍抛 HttpException，由 Router 转成统一的 JSON 错误响应。
 */
abstract class EndpointApi extends BaseApi {
	/**
	 * 响应类型，由子类覆盖；二进制类型不要带 charset。
	 */
	protected string $contentType = 'text/plain; charset=utf-8';

	/**
	 * @param mixed $data 响应数据
	 * @return Response 由子类声明内容类型的原始响应
	 */
	#[\Override]
	protected function respond( mixed $data ): Response {
		if ( ! is_string( $data ) ) {
			throw new UnexpectedValueException( 'EndpointApi::execute() 必须返回字符串正文' );
		}

		return Response::raw( $data, $this->contentType );
	}
}
