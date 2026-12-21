<?php
declare( strict_types=1 );

namespace App\Api\Endpoint;

use App\Api\EndpointApi;
use App\Http\Request;

/**
 * 纯文本响应示例：GET /api/endpoint/text?name=worker
 *
 * 响应类型为 text/plain，正文直接输出，不带 status / data / msg 信封。
 */
final class Text extends EndpointApi {
	protected string $contentType = 'text';

	/** @var string 问候对象 */
	private string $name = 'worker';

	#[\Override]
	protected function parseData( Request $request ): void {
		$this->name = (string) ( $request->getQueryString( 'name' ) ?? 'worker' );
	}

	#[\Override]
	protected function do(): string {
		return 'Hello, ' . $this->name . '!' . PHP_EOL;
	}
}
