<?php
declare( strict_types=1 );

namespace App\Api\Module\Admin;

use App\Api\Module\Posts;
use App\Http\HttpException;
use App\Http\Request;

use function is_administrator;

/**
 * 管理员文章列表模块：GET /api/module/admin/admin-posts。
 *
 * 与「我的文章」（Posts）只差三处，故继承 Posts、只覆盖差异点：
 * - 菜单：label/role/admin 门槛不同；
 * - 鉴权：按 admin 角色门槛隔离（editor 也持有 manage_others，必须按角色挡住，不能用能力判断）；
 * - 作者范围：覆盖 authorScope() 返回 null，可见全部作者；不固定 author。
 * 三组筛选、param 透传与 posts.vue 模板全部复用 Posts，不另存副本。
 */
final class AdminPosts extends Posts {
	/**
	 * 菜单声明：id 由类名约定为 admin/admin-posts（Router 拼 /api/module/admin/admin-posts）。
	 * role=admin 让菜单仅管理员可见；与 checkAccess 同门槛。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'All Posts',
			'group' => 'Manage',
			'icon'  => 'file-lines',
			'role'  => 'admin',
			'order' => 10,
		);
	}

	/**
	 * 鉴权：先拦匿名返 401，再按 admin 角色门槛返 403。editor 因持有 manage_others
	 * 不在 query 层受限，必须在这里按角色挡住，不能改用能力判断。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}

		if ( ! is_administrator() ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}
	}

	/**
	 * 模板复用 Posts：路径由 Posts 的模块路径推导，明确指向同一份 .vue，不写裸文件名。
	 * @return string 模板相对路径
	 */
	#[\Override]
	protected function getTemplateRelPath(): string {
		return Posts::getModulePath() . '.vue';
	}

	/**
	 * 管理员可见全部作者的文章，不固定 author。
	 * @return ?int 恒为 null，表示不限作者
	 */
	#[\Override]
	protected function authorScope(): ?int {
		return null;
	}
}
