<?php
declare( strict_types=1 );

namespace App\DB\Table;

use App\DB\Row;
use Medoo\Medoo;

/**
 * WordPress term_relationships 表：对象与 term_taxonomy 的关联行。
 *
 * 该表为复合主键 (object_id, term_taxonomy_id)、无自增列（对齐 WP 核心结构）：
 * $autoIncrement = false，insert 返回受影响行数（1 / 0）；$primaryKey 置空，
 * 不支持 get() / queryByFieldIds() 单行读，行级缓存精度由 $uniqueKeys 元组承担。
 * 读写入口按对象或 term_taxonomy 组织。
 */
final class TermRelationships extends Row {
	protected string $table      = 'term_relationships';
	protected string $object     = 'term_relationship';
	protected string $primaryKey = '';
	protected bool $autoIncrement = false;

	/** @var array<int, string|array<int, string>> */
	protected array $uniqueKeys = array( array( 'object_id', 'term_taxonomy_id' ) );

	/**
	 * 替换一个对象全部分类关联。
	 *
	 * @param int         $objectId         对象 ID（如文章 ID）
	 * @param array<int, int> $termTaxonomyIds term_taxonomy_id 列表
	 * @return int 新插入的关联行数（insert 的受影响行数之和）
	 */
	public function replaceTerms( int $objectId, array $termTaxonomyIds ): int {
		$this->deleteByObject( $objectId );

		$inserted = 0;
		foreach ( $termTaxonomyIds as $termTaxonomyId ) {
			if ( $this->insert(
				array(
					'object_id'        => $objectId,
					'term_taxonomy_id' => $termTaxonomyId,
				)
			) > 0 ) {
				++$inserted;
			}
		}

		return $inserted;
	}

	/**
	 * 删除一个对象全部分类关联。
	 *
	 * @param int $objectId 对象 ID
	 * @return int 删除的行数
	 */
	public function deleteByObject( int $objectId ): int {
		return $this->delete( array( 'object_id' => $objectId ) );
	}

	/**
	 * 删除某个分类关联下的全部对象关系。
	 *
	 * @param int $termTaxonomyId term_taxonomy_id
	 * @return int 删除的行数
	 */
	public function deleteByTermTaxonomy( int $termTaxonomyId ): int {
		return $this->delete( array( 'term_taxonomy_id' => $termTaxonomyId ) );
	}

	/**
	 * 一次查询多个 term_taxonomy 的关联对象数。
	 *
	 * @param array<int, int> $termTaxonomyIds term_taxonomy_id 列表
	 * @return array<int, int> term_taxonomy_id 到关联数的映射；无关联的 ID 不出现在结果中
	 */
	public function countsByTermTaxonomies( array $termTaxonomyIds ): array {
		$ids = array_values( array_unique( array_filter( $termTaxonomyIds ) ) );
		if ( $ids === array() ) {
			return array();
		}

		// 聚合表达式列不走 Row::select() 的全列缓存，直接查库。
		$rows = $this->db->select(
			$this->table,
			array(
				'term_taxonomy_id',
				'object_count' => Medoo::raw( 'COUNT(<object_id>)' ),
			),
			array(
				'term_taxonomy_id' => $ids,
				'GROUP'            => 'term_taxonomy_id',
			)
		);
		$rows = is_array( $rows ) ? $rows : array();

		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ (int) $row['term_taxonomy_id'] ] = (int) $row['object_count'];
		}

		return $counts;
	}
}
