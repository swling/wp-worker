<?php
declare( strict_types=1 );

namespace App\Api\Module;

use App\Api\ModuleApiVue;
use App\Http\HttpException;
use App\Http\Request;
use App\Schema\ContentSchema;
use App\Schema\PostStatuses;
use App\Schema\PostTypes;

/**
 * 我的文章列表模块：GET /api/module/posts。面板仅展示当前登录用户自己的文章，
 * 不按角色放开作者范围；管理员文章列表是另一个模块，另行实现。
 *
 * 照搬插件 Wnd_User_Posts / Wnd_Posts 的形态：本类只备好 module_data（param + tabs），
 * 模板放平行的 src/Api/ModuleVue/posts.vue，筛选环由插件同款 Filter 基类驱动，
 * 列表数据走 wkr_query('posts', param)（详情见模板）。
 * 与插件的差异仅在数据源：状态与类型选项来自本项目的 Schema 声明，而非 WP 全局函数。
 *
 * 作者范围由 authorScope() 给出（默认本人），管理员列表继承本类覆盖该方法即可放开，
 * 三组筛选与模板在子类间共用；故本类非 final。
 */
class Posts extends ModuleApiVue {
	/**
	 * 菜单声明：id 由类名约定为 posts（Router 拼 /api/module/posts）。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'Posts',
			'group' => 'Manage',
			'icon'  => 'file-lines',
			'order' => 20,
		);
	}

	/**
	 * 鉴权：插件 Wnd_User_Posts::check 要求登录，此处同口径。
	 * @param Request $request 当前请求
	 * @return void 无返回值，未登录抛 401
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
	}

	/**
	 * 下发给 posts.vue 的 module_data：param 是筛选初值，tabs 是三组筛选按钮。
	 * 照搬插件 parse_data 的三组结构（排序 / 状态 / 类型），选项文案在此按词表翻译后下发，
	 * 模板不跑 PHP，直接读 module_data.tabs。
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildModuleData(): array {
		$orderbyArgs = array(
			'label'   => __( 'Order by', 'wkr' ),
			'key'     => 'orderby',
			'options' => array(
				__( 'Time', 'wkr' )  => 'post_date',
				// 浏览量排序走 default-hooks.php 的 clauses 钩子：认 total_views，JOIN 统计表并改写排序。
				__( 'Views', 'wkr' ) => 'total_views',
			),
		);

		// 照搬插件：「全部」传 any，由权限层按上下文展开为默认状态集合。
		$statusOptions = array( __( 'All', 'wkr' ) => 'any' );

		foreach ( PostStatuses::getFilterNames() as $name ) {
			$statusOptions[ __( PostStatuses::getLabel( $name ), PostStatuses::getTextDomain( $name ) ) ] = $name;
		}

		$statusArgs = array(
			'label'   => __( 'Status', 'wkr' ),
			'key'     => 'status',
			'options' => $statusOptions,
		);

		// 照搬插件：「全部」传 any，由 query 层展开为全部声明类型。
		$typeOptions = array( __( 'All', 'wkr' ) => 'any' );
		$postTypes   = array();

		foreach ( PostTypes::getNames() as $name ) {
			$label      = PostTypes::getLabel( $name );
			$translated = __( $label === '' ? $name : $label, PostTypes::getTextDomain( $name ) );

			$typeOptions[ $translated ] = $name;
			$postTypes[ $name ]         = $translated;
		}

		// 与插件一致：额外暴露 revision，供已发布内容的待审副本查看。
		$typeOptions['revision'] = 'revision';

		$typeArgs = array(
			'label'   => __( 'Type', 'wkr' ),
			'key'     => 'post_type',
			'options' => $typeOptions,
		);

		// 照搬插件 'param' => $args：外壳把 hash 参数随 embed 请求传来，缓存到 $this->args，
		// 原样下发后 Filter 的 init_param 即带上刷新前的筛选，刷新页面能恢复列表状态。
		// status 缺省 any；context 固定 admin：query 层在公开上下文只允许 publish，
		// 缺 context 时选 draft/pending 等状态会被状态白名单拒绝返回 400。
		$param            = $this->args;
		$param['status']  = $param['status'] ?? 'any';
		$param['number']  = $param['number'] ?? ContentSchema::getArchivePerPage();
		$param['context'] = 'admin';
		$param['orderby'] = $param['orderby'] ?? 'post_date';

		$author = $this->authorScope();
		if ( $author !== null ) {
			$param['author'] = $author;
		}

		return array(
			'param'     => $param,
			'tabs'      => array( $orderbyArgs, $statusArgs, $typeArgs ),
			'postTypes' => $postTypes,
			'i18n'      => array(
				'new'         => __( 'New', 'wkr' ),
				'edit'        => __( 'Edit', 'wkr' ),
				'quickEdit'   => __( 'Quick Edit', 'wkr' ),
				'status'      => __( 'Status', 'wkr' ),
				'info'        => __( 'Info', 'wkr' ),
				'noPosts'     => __( 'No posts found', 'wkr' ),
				'search'      => __( 'Search', 'wkr' ),
			),
		);
	}

	/**
	 * 下发给查询的作者范围：本模块是「我的文章」，固定当前用户；返回 null 表示不限作者，
	 * 管理员列表继承本类时覆盖为 null 即可放开，无需重复筛选构造与模板。
	 * @return ?int 作者 ID；不限作者返回 null
	 */
	protected function authorScope(): ?int {
		return get_current_user_id();
	}
}
