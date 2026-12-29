<?php
declare( strict_types=1 );

namespace App\Api\Query\Admin;

use App\Api\QueryApi;
use App\DB\Table\TermTaxonomy;
use App\Http\HttpException;
use App\Http\Request;
use App\Schema\Taxonomies;
use App\Service\TermHierarchy;
use function is_administrator;
use function is_user_logged_in;

/**
 * GET /api/query/admin/term-options?taxonomy=category&exclude_tree=12
 *
 * 层级分类法的父级下拉选项：对齐 edit-tag-form.php 的 wp_dropdown_categories
 * （hide_empty=0、hierarchical=true、exclude_tree=当前 term_id）。
 * 选项值用 term_id，与 term_taxonomy.parent 同一 ID 空间；带 depth 供缩进展示。
 * 非层级分类法返回空列表。
 */
final class TermOptions extends QueryApi {
	/**
	 * 鉴权：先拦匿名返 401，再按管理员门槛返 403。
	 * @param Request $request 当前请求
	 * @return void 无返回值
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		unset( $request );
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', 'Login required' );
		}
		if ( ! is_administrator() ) {
			throw HttpException::forbidden( 'forbidden', 'Administrator required' );
		}
	}

	/**
	 * 解析 taxonomy 与排除子树参数，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，参数非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$taxonomy = trim( $request->getQueryString( 'taxonomy' ) ?? '' );
		if ( ! Taxonomies::has( $taxonomy ) ) {
			throw HttpException::badRequest( 'unknown_taxonomy', 'Unknown taxonomy' );
		}

		$excludeTree = 0;
		$rawExclude  = trim( $request->getQueryString( 'exclude_tree' ) ?? '' );
		if ( $rawExclude !== '' ) {
			if ( ! ctype_digit( $rawExclude ) || (int) $rawExclude < 1 ) {
				throw HttpException::badRequest( 'invalid_query', 'exclude_tree must be a positive integer' );
			}
			$excludeTree = (int) $rawExclude;
		}

		$this->queryArgs = array(
			'taxonomy'     => $taxonomy,
			'exclude_tree' => $excludeTree,
		);
	}

	/**
	 * 组装父级下拉选项。
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query(): array {
		$taxonomy = (string) $this->queryArgs['taxonomy'];
		if ( ! Taxonomies::isHierarchical( $taxonomy ) ) {
			return array( 'options' => array() );
		}

		$rows      = ( new TermTaxonomy() )->selectWithTerms( $taxonomy );
		$hierarchy = new TermHierarchy( $rows, (int) $this->queryArgs['exclude_tree'] );
		$ordered   = $hierarchy->order();

		$options = array();
		foreach ( $ordered as $row ) {
			$options[] = array(
				'term_id'          => (int) $row['term_id'],
				'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
				'name'             => (string) $row['name'],
				'depth'            => (int) $row['depth'],
			);
		}

		return array( 'options' => $options );
	}
}
