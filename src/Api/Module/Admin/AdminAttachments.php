<?php
declare( strict_types=1 );

namespace App\Api\Module\Admin;

use App\Api\Module\Attachments;
use App\Http\HttpException;
use App\Http\Request;

use function has_role_or_higher;

/**
 * 管理员附件列表模块：GET /api/module/admin/admin-attachments。
 *
 * 与「我的附件」（Attachments）只差三处，故继承 Attachments、只覆盖差异点：
 * - 菜单：label 与 admin 门槛不同；
 * - 鉴权：按 admin 角色门槛隔离（与 AdminPosts 同口径）；
 * - 查询范围：attachmentOwner() 返回 any，可见全部用户的附件。
 * 类型筛选、param 透传与 attachments.vue 模板全部复用，不另存副本。
 */
final class AdminAttachments extends Attachments {
	/**
	 * 菜单声明：id 由类名约定为 admin/admin-attachments。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'All Attachments',
			'group' => 'Manage',
			'icon'  => 'paperclip',
			'role'  => 'admin',
			'order' => 15,
		);
	}

	/**
	 * 鉴权：先复用父类拦匿名，再按 admin 角色门槛返 403。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		parent::checkAccess( $request );

		if ( ! has_role_or_higher( 'admin' ) ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}
	}

	/**
	 * 模板复用 Attachments：路径由模块路径推导，明确指向同一份 .vue。
	 *
	 * @return string 模板相对路径
	 */
	#[\Override]
	protected function getTemplateRelPath(): string {
		return Attachments::getModulePath() . '.vue';
	}

	/**
	 * 管理员可见全部用户的附件，不固定 user_id。
	 *
	 * @return string 恒为 any
	 */
	#[\Override]
	protected function attachmentOwner(): string {
		return 'any';
	}
}
