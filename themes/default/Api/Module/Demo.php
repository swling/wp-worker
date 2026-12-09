<?php
declare( strict_types=1 );

namespace App\Theme\Api\Module;

use App\Api\ModuleApi;
use App\Frontend\Theme;

/**
 * 主题新增模块示例：路径中的 extra 段决定主题来源，继承核心 ModuleApi。
 */
final class Demo extends ModuleApi {
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function build( array $params ): array {
		return array(
			'template' => static::renderTemplate(),
			'data'     => array(
				'source' => 'theme-module',
				'theme'  => Theme::getName(),
			),
		);
	}
}
