<?php
declare( strict_types=1 );

namespace App\Api\Module;

use App\Api\UserModuleApi;
use App\Frontend\Theme;

/**
 * 概览模块：GET /api/module/overview。
 *
 * 站点信息由本类提供，健康与用户统计由前端复用现有查询接口，不新增后端接口。
 */
final class Overview extends UserModuleApi {
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function build( array $params ): array {
		return array(
			'template' => static::renderTemplate(),
			'data'     => array(
				'site' => array(
					'theme' => Theme::getName(),
					'php'   => PHP_VERSION,
				),
			),
		);
	}
}
