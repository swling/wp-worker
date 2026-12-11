<?php
declare( strict_types=1 );

namespace App\Api\Module\PostEditor;

use App\Api\UserModuleApi;
use App\Schema\PostStatuses;
use function __;

/**
 * page 类型专属编辑表单：GET /api/module/post-editor/page。
 *
 * 由入口模块 PostEditor 按 post_type 查找并换挂（编辑器类型表单分发的首个消费者）。
 * 页面没有 category / post_tag 等 term，表单不含 term 区；页面详情以 post_name
 * 作为 URL 标识，别名字段强调显式填写。
 */
final class Page extends UserModuleApi {
	/** @var array<int, string> 编辑逻辑在公共构建器 assets/post-editor.js。 */
	protected array $deps = array( '/assets/post-editor.js' );

	/**
	 * 交付 page 表单模板与初始参数。
	 * @param array<string, mixed> $params 模块参数
	 * @return array{template: string, data: array<string, mixed>}
	 */
	#[\Override]
	protected function build( array $params ): array {
		$postId = isset( $params['post_id'] ) ? (int) $params['post_id'] : 0;
		$status = array();

		foreach ( PostStatuses::getEditorOptions() as $name => $original ) {
			$status[ $name ] = __( $original, PostStatuses::getTextDomain( $name ) );
		}

		return array(
			'template' => static::renderTemplate( array( 'status_options' => $status ) ),
			'data'     => array(
				'post_id'        => $postId,
				'post_type'      => 'page',
				'form_module'    => 'post-editor/page',
				'status_options' => $status,
				'confirm_delete' => __( 'Delete this post?', 'wkr' ),
				'saved_text'     => __( 'Saved', 'wkr' ),
			),
		);
	}
}
