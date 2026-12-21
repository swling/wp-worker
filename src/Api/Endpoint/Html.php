<?php
declare( strict_types=1 );

namespace App\Api\Endpoint;

use App\Api\EndpointApi;
use App\Http\Request;

/**
 * HTML 响应示例：GET /api/endpoint/html?name=worker
 *
 * 与 Text 的差别只有 $contentType 与正文内容，输出类型完全由子类决定。
 */
final class Html extends EndpointApi {
	protected string $contentType = 'html';

	/** @var string 页面标题里的名字 */
	private string $name = 'worker';

	#[\Override]
	protected function parseData( Request $request ): void {
		$this->name = (string) ( $request->getQueryString( 'name' ) ?? 'worker' );
	}

	#[\Override]
	protected function do(): string {
		$name = htmlspecialchars( $this->name, ENT_QUOTES, 'UTF-8' );

		return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>Endpoint</title></head>'
			. '<body><h1>Hello, ' . $name . '</h1></body></html>';
	}
}
