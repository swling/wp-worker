<?php
declare( strict_types=1 );

namespace App\Api\Module;

use App\Api\UserModuleApi;

/**
 * 权限查看模块：GET /api/module/permissions。
 *
 * 只提供模板与空数据壳，登录用户与能力由前端读 GET /api/query/auth/session，
 * 不新增后端接口、不重复实现权限判断，便于对照测试角色与能力的解析结果。
 */
final class Permissions extends UserModuleApi {
	/**
	 * @param array<string, mixed> $params 模块参数
	 * @return array<string, mixed> 模板与数据
	 */
	#[\Override]
	protected function build( array $params ): array {
		return array(
			'template' => static::renderTemplate(),
			'data'     => array(),
		);
	}
}
