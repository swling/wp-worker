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
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		return array( 'message' => $request->body( 'message', '' ) ?? '' );
	}

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		return array(
			'source'  => 'theme-action',
			'theme'   => Theme::getName(),
			'message' => $input['message'],
		);
	}
}
