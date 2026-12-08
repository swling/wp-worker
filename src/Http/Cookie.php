<?php
declare( strict_types=1 );

namespace App\Http;

/**
 * 会话 cookie 的写入封装：只生成 Set-Cookie 响应头，不直接调用 setcookie()。
 *
 * 令牌放在 httpOnly cookie 里，浏览器自动携带，脚本读不到；SameSite=Strict 挡
 * 跨站请求携带，Secure 在 https 请求与受信任反代下加上。响应头由 Response 统一发送，
 * 以兼容 worker 常驻内存模式。
 */
final class Cookie {
	public const TOKEN_NAME = 'wkr_token';

	/**
	 * 写入令牌 cookie。
	 * @param Response $response 待附加响应头的响应
	 * @param Request $request 当前请求，用于判定是否加 Secure
	 * @param string $token 令牌值
	 * @param int $maxAge cookie 有效期秒数
	 * @return Response 带 Set-Cookie 的响应
	 */
	public static function attach( Response $response, Request $request, string $token, int $maxAge ): Response {
		$parts = array(
			static::TOKEN_NAME . '=' . rawurlencode( $token ),
			'Path=/',
			'HttpOnly',
			'SameSite=Strict',
			'Max-Age=' . max( 0, $maxAge ),
		);

		if ( $request->isSecure() ) {
			$parts[] = 'Secure';
		}

		return $response->withHeader( 'Set-Cookie', implode( '; ', $parts ) );
	}

	/**
	 * 清除令牌 cookie：发送同名过期 cookie 覆盖浏览器里的值。
	 * @param Response $response 待附加响应头的响应
	 * @param Request $request 当前请求，用于判定是否加 Secure
	 * @return Response 带 Set-Cookie 的响应
	 */
	public static function forget( Response $response, Request $request ): Response {
		$parts = array(
			static::TOKEN_NAME . '=',
			'Path=/',
			'HttpOnly',
			'SameSite=Strict',
			'Max-Age=0',
			'Expires=Thu, 01 Jan 1970 00:00:00 GMT',
		);

		if ( $request->isSecure() ) {
			$parts[] = 'Secure';
		}

		return $response->withHeader( 'Set-Cookie', implode( '; ', $parts ) );
	}
}
