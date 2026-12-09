<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\LoggedMedoo;

/**
 * WordPress terms / term_taxonomy 表的读取封装。
 *
 * 只提供按 taxonomy + slug 定位 term 的能力：slug 在 terms 表，taxonomy 在 term_taxonomy 表，
 * 因此用 Medoo 的连接查询一次取回，调用方不接触 SQL。表名由 Medoo 按当前连接前缀补齐。
 */
final class Terms {
	private readonly LoggedMedoo $db;

	/**
	 * 从 $GLOBALS['wpdb'] 取当前域名的连接，与 Row 的取连接方式一致。
	 */
	public function __construct() {
		global $wpdb;

		$this->db = $wpdb->medoo();
	}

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
}
