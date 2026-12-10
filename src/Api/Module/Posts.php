<?php
declare( strict_types=1 );

namespace App\Api\Module;

use App\Api\UserModuleApi;
use App\Schema\PostTypes;

/**
 * 文章列表模块：GET /api/module/posts。
 *
 * 数据仍由前端复用 GET /api/query/posts，本类只交付已翻译的模板、资源地址与
 * 初始化数据。状态筛选不放进来：公开接口只放行 publish，放宽会改变安全边界。
 */
final class Posts extends UserModuleApi {
	/** @var array<int, string> */
	protected array $deps = array( '/assets/list.js' );

	/**
	 * @param array<string, mixed> $params
	 * @return array{template: string, data: array<string, mixed>}
	 */
	#[\Override]
	protected function build( array $params ): array {
		$types = PostTypes::getNames();

		if ( $types === array() ) {
			$types = array( 'post', 'page' );
		}

		return array(
			'template' => static::renderTemplate(),
			'data'     => array(
				'types'    => $types,
				'statuses' => array( 'publish', 'pending', 'draft', 'auto-draft' ),
				'status_labels' => array(
					'publish'    => __( 'Published', 'wkr' ),
					'pending'    => __( 'Pending review', 'wkr' ),
					'draft'      => __( 'Draft', 'wkr' ),
					'auto-draft' => __( 'Auto-draft', 'wkr' ),
				),
			),
		);
	}
}
