<?php
declare( strict_types=1 );

namespace App\Api\Module\Post;

use App\Api\ModuleApiVue;
use App\DB\Table\Posts;
use App\Http\HttpException;
use App\Http\Request;
use App\Permission\PostPermissionController;
use App\Schema\PostStatuses;
use function __;

/**
 * 文章状态表单模块：GET /api/module/post/post-status-form?post_id=12。
 *
 * 供 posts 列表的 Status 按钮经 wkr_ajax_modal 弹窗加载，对齐插件 Wnd_Post_Status_Form：
 * 列出可写状态单选、标出当前状态，提交走 post/update-status 动作（删除另走 post/delete，不在此列）。
 * 权限与 ID 定位沿用 PostForm 模块：匿名先挡，带 id 的对象级编辑权交给 PPC 裁决。
 * 本模块只下发数据与选模板；状态写入与发布门槛由 post/update-status 动作统一把关，不在此重复校验。
 */
final class PostStatusForm extends ModuleApiVue {
	/** @var int 目标文章 ID，0 表示未传（checkAccess 会挡下） */
	private int $editingPostId = 0;

	/** @var array<string, mixed> 原文行，供模板标出当前状态 */
	private array $post = array();

	/**
	 * 鉴权：匿名先挡，ID 按 URL 定位，对象级编辑权交给 PPC。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，鉴权失败抛 401 / 403 / 404
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		PostPermissionController::requireAuthenticated();

		$postId = $this->readPostId( $request );
		if ( $postId <= 0 ) {
			throw HttpException::validationError( array( 'post_id' => __( 'post_id is required', 'wkr' ) ) );
		}

		$post = ( new Posts() )->get( $postId );
		if ( $post === null ) {
			throw HttpException::notFound( 'not_found', __( 'Post not found', 'wkr' ) );
		}

		PostPermissionController::getInstance( (string) $post['post_type'] )->checkEdit( $post );
		$this->editingPostId = $postId;
		$this->post          = $post;
	}

	/**
	 * 下发表单数据：状态选项、当前状态与文案；模板不跑 PHP，文案在此翻译后下发。
	 *
	 * @return array<string, mixed> 前端初始化数据
	 */
	#[\Override]
	protected function buildModuleData(): array {
		$statuses = array();

		foreach ( PostStatuses::getWritableNames() as $name ) {
			$statuses[] = array(
				'value' => $name,
				'label' => __( PostStatuses::getLabel( $name ), PostStatuses::getTextDomain( $name ) ),
			);
		}

		return array(
			'post_id'        => $this->editingPostId,
			'current_status' => (string) ( $this->post['post_status'] ?? '' ),
			'statuses'       => $statuses,
			'i18n'           => array(
				'submit'     => __( 'Submit', 'wkr' ),
				'submitting' => __( 'Saving…', 'wkr' ),
				'cancel'     => __( 'Cancel', 'wkr' ),
				'required'   => __( 'Please select a status', 'wkr' ),
			),
		);
	}

	/**
	 * 读取编辑目标 ID：按 URL 参数定位，非法值当未传。
	 *
	 * @param Request $request 当前请求
	 * @return int 文章 ID，0 表示未传
	 */
	private function readPostId( Request $request ): int {
		$raw = $request->getQueryString( 'post_id' ) ?? '';
		if ( $raw === '' || ! ctype_digit( $raw ) ) {
			return 0;
		}

		return (int) $raw;
	}
}
