<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;
use PDO;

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
	 * 按分类法与父级取同名项，供新建与更新时拦截同层级重名；名称按小写比较，跨 SQLite 与 MySQL 归类差异一致。
	 *
	 * @param string $taxonomy      分类法名，限定同层级比较的范围
	 * @param string $name          待查名称，与同父级项逐一比较
	 * @param int    $parent        父项 term_id，顶级为 0
	 * @param int    $excludeTermId 排除的 term_id，更新时传自身以免把改名大小写误判为重名
	 * @return ?array<string, mixed> 命中为含 term_id / term_taxonomy_id / name / slug 的行，未命中返回 null
	 */
	public function getByNameInParent( string $taxonomy, string $name, int $parent, int $excludeTermId = 0 ): ?array {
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
			if ( $excludeTermId > 0 && (int) $row['term_id'] === $excludeTermId ) {
				continue;
			}
			if ( strtolower( (string) $row['name'] ) === $needle ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * 插入后置信查重：按分类法与 slug 找 term_id 更小的项，供并发写入后复用更早的项。
	 * 对齐 wp_insert_term 的置信查重；MySQL 下用锁定读做当前读，否则 REPEATABLE READ
	 * 事务内的一致性读看不到并发事务刚提交的行。
	 *
	 * @param string $taxonomy 分类法名，slug 在本分类法内应唯一
	 * @param string $slug     本次写入的 slug
	 * @param int    $termId   本次写入的 term_id，只匹配更早创建的行
	 * @return ?array<string, mixed> 命中为含 term_id / term_taxonomy_id 的旧行，未命中返回 null
	 */
	public function getOlderSlugMatch( string $taxonomy, string $slug, int $termId ): ?array {
		$sql = 'SELECT t.term_id, tt.term_taxonomy_id FROM <terms> t'
			. ' INNER JOIN <term_taxonomy> tt ON tt.term_id = t.term_id'
			. ' WHERE t.slug = :slug AND tt.taxonomy = :taxonomy AND t.term_id < :term_id'
			. ' ORDER BY t.term_id ASC LIMIT 1';
		// 锁定读把查询改为当前读，才能看到并发已提交的同类项；SQLite 不支持该语法，测试环境保持普通读。
		if ( $this->db->type === 'mysql' ) {
			$sql .= ' FOR UPDATE';
		}

		$statement = $this->db->query(
			$sql,
			array(
				':slug'     => $slug,
				':taxonomy' => $taxonomy,
				':term_id'  => $termId,
			)
		);
		$row = $statement?->fetch( PDO::FETCH_ASSOC );

		return is_array( $row ) && $row !== array() ? $row : null;
	}

	/**
	 * 更新后置信查重：按分类法与 slug 找除当前项外的同 slug 项，供并发改 slug 后复核唯一性。
	 * 与 getOlderSlugMatch() 同样用锁定读做当前读，区别是不按 term_id 大小筛选，
	 * 因为更新的两个项谁先提交没有固定先后；SQLite 不支持锁定读，测试环境保持普通读。
	 *
	 * @param string $taxonomy 分类法名，slug 在本分类法内应唯一
	 * @param string $slug     本次写入的 slug
	 * @param int    $termId   当前更新项的 term_id，比较时排除自身
	 * @return ?array<string, mixed> 命中为含 term_id / term_taxonomy_id 的其他项，未命中返回 null
	 */
	public function getOtherSlugMatch( string $taxonomy, string $slug, int $termId ): ?array {
		$sql = 'SELECT t.term_id, tt.term_taxonomy_id FROM <terms> t'
			. ' INNER JOIN <term_taxonomy> tt ON tt.term_id = t.term_id'
			. ' WHERE t.slug = :slug AND tt.taxonomy = :taxonomy AND t.term_id <> :term_id'
			. ' ORDER BY t.term_id ASC LIMIT 1';
		if ( $this->db->type === 'mysql' ) {
			$sql .= ' FOR UPDATE';
		}

		$statement = $this->db->query(
			$sql,
			array(
				':slug'     => $slug,
				':taxonomy' => $taxonomy,
				':term_id'  => $termId,
			)
		);
		$row = $statement?->fetch( PDO::FETCH_ASSOC );

		return is_array( $row ) && $row !== array() ? $row : null;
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
