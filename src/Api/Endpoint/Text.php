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
	protected string $contentType = 'text/plain; charset=utf-8';

	#[\Override]
	protected function validate( Request $request ): array {
		return array( 'name' => $request->queryString( 'name' ) ?? 'worker' );
	}

	#[\Override]
	protected function execute( array $input ): string {
		return 'Hello, ' . (string) $input['name'] . '!' . PHP_EOL;
	}
}
