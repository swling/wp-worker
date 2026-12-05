<?php
declare( strict_types=1 );

namespace App\Http;

/**
 * 跨域响应头处理：默认允许任意 Origin，Bearer 令牌鉴权不依赖 cookie。
 *
 * 只处理响应头，不参与鉴权与业务。预检在路由前短路为 204，不建立数据库连接。
 * 用 Allow-Origin: * 而不是回显 Origin：不配 credentials，浏览器允许带
 * Authorization 头的跨域请求；将来若引入 cookie 鉴权，才需要改成回显 Origin 并加 Vary。
 */
final class Cors {
	private const EXPOSE_HEADERS = 'X-Renewed-Token';
	private const MAX_AGE        = '600';

	/**
	 * 请求入口的唯一决策点：预检返回 204 响应供调用方直接发送，其余返回 null 继续正常流程。
	 * @param Request $request 当前请求
	 * @return ?Response 预检响应，非预检请求返回 null
	 */
	public static function handle( Request $request ): ?Response {
		if ( ! static::isPreflight( $request ) ) {
			return null;
		}

		return static::preflightResponse( $request );
	}

	/**
	 * 是否是需要短路的预检请求：OPTIONS 且带 Origin 与预检方法头。
	 * @param Request $request 当前请求
	 * @return bool 是否为 CORS 预检请求
	 */
	private static function isPreflight( Request $request ): bool {
		if ( $request->method() !== 'OPTIONS' ) {
			return false;
		}
		if ( $request->header( 'Origin' ) === null ) {
			return false;
		}

		return $request->header( 'Access-Control-Request-Method' ) !== null;
	}

	/**
	 * 预检响应：204 空正文，回显浏览器要带的头和方法，不进入业务接口。
	 * @param Request $request 当前请求
	 * @return Response 204 预检响应
	 */
	private static function preflightResponse( Request $request ): Response {
		$response = Response::raw( '', 'text/plain; charset=utf-8', 204 );
		$response = static::apply( $request, $response );

		// 浏览器在预检里声明实际要带的头与方法，原样回显即可，避免用固定列表限制扩展。
		$headers = $request->header( 'Access-Control-Request-Headers' );
		if ( $headers !== null ) {
			$response = $response->withHeader( 'Access-Control-Allow-Headers', $headers );
		}

		$method = $request->header( 'Access-Control-Request-Method' );
		if ( $method !== null ) {
			$response = $response->withHeader( 'Access-Control-Allow-Methods', $method );
		}

		return $response;
	}

	/**
	 * 给响应补跨域头；只有带 Origin 的请求才需要。
	 * @param Request $request 当前请求
	 * @param Response $response 待发送响应
	 * @return Response 补上 CORS 响应头后的响应
	 */
	public static function apply( Request $request, Response $response ): Response {
		if ( $request->header( 'Origin' ) === null ) {
			return $response;
		}

		$response = $response->withHeader( 'Access-Control-Allow-Origin', '*' );
		$response = $response->withHeader( 'Access-Control-Expose-Headers', static::EXPOSE_HEADERS );
		$response = $response->withHeader( 'Access-Control-Max-Age', static::MAX_AGE );

		return $response;
	}
}
