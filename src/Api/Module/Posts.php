<?php
declare( strict_types=1 );

namespace App\Api\Module;

use App\Api\UserModuleApi;
use App\Schema\PostStatuses;
use App\Schema\PostTypes;
use function __;

/**
 * 文章列表模块：GET /api/module/posts。
 *
 * 数据仍由前端复用 GET /api/query/posts，本类只交付已翻译的模板、资源地址与
 * 初始化数据。状态筛选列出全部已声明状态，实际放行由查询接口按上下文裁决。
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

		$statusLabels = array();

		foreach ( array_keys( PostStatuses::getAll() ) as $name ) {
			$statusLabels[ $name ] = __( PostStatuses::getLabel( $name ), PostStatuses::getTextDomain( $name ) );
		}

		$typeLabels = array();
		foreach ( $types as $type ) {
			$typeLabels[ $type ] = __( PostTypes::getLabel( $type ), PostTypes::getTextDomain( $type ) );
		}

		return array(
			'template' => static::renderTemplate(),
			'data'     => array(
				'types'         => $types,
				'type_labels'   => $typeLabels,
				'statuses'      => array_keys( $statusLabels ),
				'status_labels' => $statusLabels,
			),
		);
	}
}
