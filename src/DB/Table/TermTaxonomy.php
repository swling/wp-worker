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
}
