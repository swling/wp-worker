<?php
declare( strict_types=1 );

namespace App\Api\Module;

use App\Api\ModuleApiVue;
use App\Http\HttpException;
use App\Http\Request;
use App\Schema\ContentSchema;

use function get_current_user_id;
use function is_manager;
use function is_user_logged_in;

/**
 * 我的附件列表模块：GET /api/module/attachments。
 *
 * 照搬插件 Wnd\Module\User\Wnd_Attachments：只备好 module_data（param / tabs / i18n /
 * is_manager），模板放平行的 src/Api/ModuleVue/attachments.vue，列表数据走
 * wkr_query('attachments', param)。管理端模块继承本类，只覆盖查询范围、菜单与鉴权。
 *
 * 查询范围由 attachmentOwner() 给出：默认当前用户，返回 any 表示不限用户。
 * 服务端恒覆盖请求里的 user_id，避免 hash 参数放大查询范围。
 */
class Attachments extends ModuleApiVue {
	/**
	 * 菜单声明：id 由类名约定为 attachments（Router 拼 /api/module/attachments）。
	 * @return array<string, mixed>
	 */
	public static function getMenuConfig(): array {
		return array(
			'label' => 'Attachments',
			'group' => 'Manage',
			'icon'  => 'paperclip',
			'order' => 30,
		);
	}

	/**
	 * 鉴权：插件 Wnd_Attachments::check 要求登录，此处同口径。
	 *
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
	 * 下发给 attachments.vue 的 module_data：筛选初值、类型 tabs、翻译文案与管理标记。
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function buildModuleData(): array {
		$tabs = array(
			array(
				'label'   => __( 'Type', 'wkr' ),
				'key'     => 'type',
				'options' => array(
					__( 'All', 'wkr' )   => 'any',
					__( 'Image', 'wkr' ) => 'image',
					__( 'Video', 'wkr' ) => 'video',
					__( 'Audio', 'wkr' ) => 'audio',
					__( 'File', 'wkr' )  => 'file',
				),
			),
		);

		$i18n = array(
			'select_page'             => __( 'Select this page', 'wkr' ),
			'selected'                => __( '%d selected', 'wkr' ),
			'delete_selected'         => __( 'Delete selected', 'wkr' ),
			'empty'                   => __( 'No attachments', 'wkr' ),
			'confirm_delete'          => __( 'Delete this attachment? This cannot be undone.', 'wkr' ),
			'confirm_delete_selected' => __( 'Delete %d selected attachments? This cannot be undone.', 'wkr' ),
			'delete_failed'           => __( '%d attachments failed to delete. Please refresh and retry.', 'wkr' ),
		);

		// 外壳把 hash 参数随 embed 请求传来，原样下发后 Filter 的 init_param 带上刷新前的筛选。
		$param            = $this->args;
		$param['type']    = $param['type'] ?? 'any';
		$param['status']  = $param['status'] ?? 'any';
		$param['number']  = $param['number'] ?? ContentSchema::getArchivePerPage();
		$param['user_id'] = $this->attachmentOwner();

		return array(
			'param'      => $param,
			'tabs'       => $tabs,
			'i18n'       => $i18n,
			'is_manager' => is_manager() ? 1 : 0,
		);
	}

	/**
	 * 下发给查询的作者范围：本模块是「我的附件」，固定当前用户；
	 * 管理端覆盖为 any 即可放开，模板与筛选构造全部共用。
	 *
	 * @return string 用户 ID 或 any
	 */
	protected function attachmentOwner(): string {
		return (string) get_current_user_id();
	}
}
