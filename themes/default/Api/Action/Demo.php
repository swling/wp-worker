<?php
declare( strict_types=1 );

namespace App\Theme\Api\Action;

use App\Api\ActionApi;
use App\Frontend\Theme;
use App\Http\Request;

/**
 * 主题新增 action 示例：路径中的 extra 段决定主题来源，继承核心 ActionApi。
 */
final class Demo extends ActionApi {
	/** @var string 请求消息 */
	private string $message = '';

	/**
	 * 解析消息字段，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$this->message = (string) ( $request->getBody( 'message', '' ) ?? '' );
	}

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute(): array {
		return array(
			'source'  => 'theme-action',
			'theme'   => Theme::getName(),
			'message' => $this->message,
		);
	}
}
