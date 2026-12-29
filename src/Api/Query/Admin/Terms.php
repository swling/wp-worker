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
 * GET /api/query/admin/terms?taxonomy=category&search=&paged=1&number=20
 *
 * 管理端分类项列表：对齐 wp-admin/edit-tags.php 的搜索、层级展示与分页。
 * 一次 JOIN 取回该分类法的行，层级分类按父在前、子在后的顺序输出并附 depth，
 * 搜索时按 name / slug 过滤并平铺（对齐 WP_Terms_List_Table::_rows 搜索时忽略嵌套）。
 * 列表依赖 terms / term_taxonomy / term_relationships 三表代际失效。
 */
final class Terms extends QueryApi {
	/** 多行列表查询，显式开启查询缓存。 */
	protected bool $cacheEnabled = true;

	/**
	 * 列表依赖三表：terms 与 term_taxonomy 影响行与层级，term_relationships 影响 count。
	 * @return array<int, string>
	 */
	#[\Override]
	protected function cacheTables(): array {
		return array( 'terms', 'term_taxonomy', 'term_relationships' );
	}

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
	 * 解析 taxonomy、search 与分页参数，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，参数非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$taxonomy = trim( $request->getQueryString( 'taxonomy' ) ?? '' );
		if ( ! Taxonomies::has( $taxonomy ) ) {
			throw HttpException::badRequest( 'unknown_taxonomy', 'Unknown taxonomy' );
		}

		$paged  = $this->parsePositiveInt( $request->getQueryString( 'paged' ), 1 );
		$number = $this->parsePositiveInt( $request->getQueryString( 'number' ), 20 );
		if ( $number > 100 ) {
			throw HttpException::badRequest( 'invalid_query', 'number must not exceed 100' );
		}

		$this->queryArgs = array(
			'taxonomy' => $taxonomy,
			'search'   => trim( $request->getQueryString( 'search' ) ?? '' ),
			'paged'    => $paged,
			'number'   => $number,
		);
	}

	/**
	 * 查询并组装当前页的层级列表。
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query(): array {
		$taxonomy = (string) $this->queryArgs['taxonomy'];
		$search   = (string) $this->queryArgs['search'];
		$paged    = (int) $this->queryArgs['paged'];
		$number   = (int) $this->queryArgs['number'];

		$rows = $this->normalizeRows( ( new TermTaxonomy() )->selectWithTerms( $taxonomy ) );
		if ( $search !== '' ) {
			$rows = $this->filterBySearch( $rows, $search );
		}

		$hierarchical = Taxonomies::isHierarchical( $taxonomy );
		if ( $hierarchical && $search === '' ) {
			$hierarchy = new TermHierarchy( $rows );
			$ordered   = $hierarchy->order();
		} else {
			$ordered = $rows;
		}

		$total   = count( $ordered );
		$offset  = ( $paged - 1 ) * $number;
		$items   = array_slice( $ordered, $offset, $number );
		$hasMore = $total > $offset + count( $items );

		return array(
			'items'        => $items,
			'total'        => $total,
			'has_more'     => $hasMore,
			'page'         => $paged,
			'per_page'     => $number,
			'taxonomy'     => $taxonomy,
			'hierarchical' => $hierarchical,
		);
	}

	/**
	 * 解析正整数参数；未提供时取默认值，非法时抛 400。
	 * @param ?string $raw          查询串原值
	 * @param int     $defaultValue 缺省值
	 * @return int 解析后的正整数
	 */
	private function parsePositiveInt( ?string $raw, int $defaultValue ): int {
		if ( $raw === null || trim( $raw ) === '' ) {
			return $defaultValue;
		}
		if ( ! ctype_digit( trim( $raw ) ) || (int) trim( $raw ) < 1 ) {
			throw HttpException::badRequest( 'invalid_query', 'paged and number must be positive integers' );
		}

		return (int) trim( $raw );
	}

	/**
	 * 把数据库行的整数列归一为 int，统一补 depth=0。
	 * @param array<int, array<string, mixed>> $rows 原始行
	 * @return array<int, array<string, mixed>> 归一化后的行
	 */
	private function normalizeRows( array $rows ): array {
		$normalized = array();
		foreach ( $rows as $row ) {
			$normalized[] = array(
				'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
				'term_id'          => (int) $row['term_id'],
				'name'             => (string) $row['name'],
				'slug'             => (string) $row['slug'],
				'description'      => (string) $row['description'],
				'parent'           => (int) $row['parent'],
				'count'            => (int) $row['count'],
				'depth'            => 0,
			);
		}

		return $normalized;
	}

	/**
	 * 按名称或别名过滤；对齐 WP get_terms( search ) 同时匹配两列。
	 * @param array<int, array<string, mixed>> $rows   归一化后的行
	 * @param string                           $search 搜索词
	 * @return array<int, array<string, mixed>> 命中的行
	 */
	private function filterBySearch( array $rows, string $search ): array {
		$matched = array();
		foreach ( $rows as $row ) {
			if ( stripos( $row['name'], $search ) !== false || stripos( $row['slug'], $search ) !== false ) {
				$matched[] = $row;
			}
		}

		return $matched;
	}
}
