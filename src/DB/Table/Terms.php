<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;

/**
 * WordPress terms 表封装，附带按 taxonomy + slug 跨表定位 term 的能力。
 *
 * slug 在 terms 表，taxonomy 在 term_taxonomy 表，连接查询一次取回，
 * 调用方不接触 SQL。行级写入沿用 Row 基类，钩子标签按 term 走。
 */
final class Terms extends Row {
	protected string $table      = 'terms';
	protected string $object     = 'term';
	protected string $primaryKey = 'term_id';

	/** @var array<int, string> */
	protected array $required = array( 'name' );

	/**
	 * 按 taxonomy 与 slug 查一条 term；未命中返回 null。
	 *
	 * @param string $taxonomy 分类法名
	 * @param string $slug 分类项别名
	 * @return ?array<string, mixed> term 行，含 term_id / term_taxonomy_id / taxonomy / name / slug
	 */
	public function getBySlug( string $taxonomy, string $slug ): ?array {
		$row = $this->db->get(
			'term_taxonomy',
			array(
				'[><]terms' => array( 'term_id' => 'term_id' ),
			),
			array(
				'term_taxonomy.term_taxonomy_id',
				'term_taxonomy.term_id',
				'term_taxonomy.taxonomy',
				'terms.name',
				'terms.slug',
			),
			array(
				'term_taxonomy.taxonomy' => $taxonomy,
				'terms.slug'             => $slug,
			)
		);

		return is_array( $row ) && $row !== array() ? $row : null;
	}

	/**
	 * 按分类法与父级取同名项，供新建时拦截同层级重名；名称按小写比较，跨 SQLite 与 MySQL 归类差异一致。
	 *
	 * @param string $taxonomy 分类法名，限定同层级比较的范围
	 * @param string $name     待查名称，与同父级项逐一比较
	 * @param int    $parent   父项 term_id，顶级为 0
	 * @return ?array<string, mixed> 命中为含 term_id / term_taxonomy_id / name / slug 的行，未命中返回 null
	 */
	public function getByNameInParent( string $taxonomy, string $name, int $parent ): ?array {
		$rows = $this->db->select(
			'term_taxonomy',
			array(
				'[><]terms' => array( 'term_id' => 'term_id' ),
			),
			array(
				'term_taxonomy.term_taxonomy_id',
				'term_taxonomy.term_id',
				'terms.name',
				'terms.slug',
			),
			array(
				'term_taxonomy.taxonomy' => $taxonomy,
				'term_taxonomy.parent'   => $parent,
			)
		);
		if ( ! is_array( $rows ) ) {
			return null;
		}

		$needle = strtolower( $name );
		foreach ( $rows as $row ) {
			if ( strtolower( (string) $row['name'] ) === $needle ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * 按 taxonomy 与名称查一条 term；未命中返回 null。
	 *
	 * @param string $taxonomy 分类法名
	 * @param string $name     分类项名称
	 * @return ?array<string, mixed> term 行，含 term_id / term_taxonomy_id / taxonomy / name / slug
	 */
	public function getByName( string $taxonomy, string $name ): ?array {
		$row = $this->db->get(
			'term_taxonomy',
			array(
				'[><]terms' => array( 'term_id' => 'term_id' ),
			),
			array(
				'term_taxonomy.term_taxonomy_id',
				'term_taxonomy.term_id',
				'term_taxonomy.taxonomy',
				'terms.name',
				'terms.slug',
			),
			array(
				'term_taxonomy.taxonomy' => $taxonomy,
				'terms.name'             => $name,
			)
		);

		return is_array( $row ) && $row !== array() ? $row : null;
	}
}
