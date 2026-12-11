<?php
declare( strict_types=1 );

namespace App\Api\Module\PostEditor;

use App\Api\UserModuleApi;
use App\Schema\PostStatuses;
use function __;

/**
 * post 类型专属编辑表单：GET /api/module/post-editor/post。
 *
 * 由入口模块 PostEditor 按 post_type 分发换挂；post 类型挂 category / post_tag，
 * 表单含 term 区（层级树平铺渲染）。装载/保存/删除逻辑在公共构建器
 * assets/post-editor.js，本模块只交付模板与初始参数。
 */
final class Post extends UserModuleApi {
	/** @var array<int, string> 编辑逻辑在公共构建器 assets/post-editor.js。 */
	protected array $deps = array( '/assets/post-editor.js' );

	/**
	 * 交付 post 表单模板与初始参数。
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
				'post_type'      => 'post',
				'form_module'    => 'post-editor/post',
				'status_options' => $status,
				'confirm_delete' => __( 'Delete this post?', 'wkr' ),
				'saved_text'     => __( 'Saved', 'wkr' ),
			),
		);
	}
}
