<?php
declare( strict_types=1 );

namespace App\Api\Action;

use App\Api\ActionApi;
use App\Http\Request;

/**
 * POST /api/action/ping
 *
 * 不写入数据库，仅演示 Action 类型接口的结构：参数从请求体读取（JSON 或表单）。
 * 真实的写接口在 execute() 中通过 $this->database 操作 Medoo。
 */
final class Ping extends ActionApi {
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		return array( 'name' => $request->body( 'name', 'anonymous' ) );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		return array(
			'pong' => true,
			'name' => (string) $input['name'],
		);
	}
}
