<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * WordPress term_taxonomy 表：term 与分类法的关联行。
 */
final class TermTaxonomy extends Row {
	protected string $table      = 'term_taxonomy';
	protected string $object     = 'term_taxonomy';
	protected string $primaryKey = 'term_taxonomy_id';

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( array( 'term_id', 'taxonomy' ) );

	/** @var array<int, string> */
	protected array $required = array( 'term_id', 'taxonomy' );

	/**
	 * 按 term 与分类法定位关联行。
	 *
	 * @param int    $termId   term ID
	 * @param string $taxonomy 分类法名
	 * @return ?array<string, mixed> 命中为关联行，未命中返回 null
	 */
	public function getByTermAndTaxonomy( int $termId, string $taxonomy ): ?array {
		return $this->find(
			array(
				'term_id'  => $termId,
				'taxonomy' => $taxonomy,
			)
		);
	}

	/**
	 * 按分类法一次 JOIN 取回关联行与 terms 行的组合数据，按名称升序。
	 * 列表与父级下拉共用这份结果，避免逐条查 terms 表。
	 *
	 * @param string $taxonomy 分类法名
	 * @return array<int, array<string, mixed>> 含 term_taxonomy_id / term_id / name / slug / description / parent / count
	 */
	public function selectWithTerms( string $taxonomy ): array {
		$rows = $this->db->select(
			'term_taxonomy',
			array( '[><]terms' => array( 'term_id' => 'term_id' ) ),
			array(
				'term_taxonomy.term_taxonomy_id',
				'term_taxonomy.term_id',
				'term_taxonomy.taxonomy',
				'term_taxonomy.description',
				'term_taxonomy.parent',
				'term_taxonomy.count',
				'terms.name',
				'terms.slug',
			),
			array(
				'term_taxonomy.taxonomy' => $taxonomy,
				'ORDER'                  => array( 'terms.name' => 'ASC' ),
			)
		);

		return is_array( $rows ) ? $rows : array();
	}
}
