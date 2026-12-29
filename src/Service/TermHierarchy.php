<?php
declare( strict_types=1 );

namespace App\Service;

/**
 * 分类项层级编排：把同一分类法的 term 行排成父在前、子在后的顺序并附 depth。
 *
 * parent 存父项 term_id（WP 语义）。列表与父级下拉共用这份排序，
 * 支持对齐 wp_dropdown_categories( exclude_tree ) 的子树排除；不查库、不判权限。
 * 每次编排创建一个实例，构造时固定输入，不复用、不需要复位。
 */
final class TermHierarchy {
	/** @var array<int, array<string, mixed>> term_id 到行的映射 */
	private array $rowsById = array();

	/** @var array<int, array<int, int>> 父项 term_id 到子项 term_id 列表 */
	private array $childrenByParent = array();

	/** @var array<int, true> 需排除的 term_id 集合 */
	private array $excludedIds = array();

	/** @var array<int, true> 已输出的 term_id 集合，防止层级环死循环 */
	private array $visitedIds = array();

	/** @var array<int, array<string, mixed>> 已排好序的结果行 */
	private array $orderedRows = array();

	/**
	 * 固定本次编排的行与排除子树。
	 *
	 * @param array<int, array<string, mixed>> $rows        term 行列表，须含 term_id 与 parent
	 * @param int                              $excludeTree 排除的 term_id 及其后代，0 表示不排除
	 */
	public function __construct( array $rows, int $excludeTree = 0 ) {
		$this->indexRows( $rows );
		if ( $excludeTree > 0 ) {
			$this->collectSubtree( $excludeTree );
		}
	}

	/**
	 * 输出层级有序行，每行附 depth（根层为 0）。
	 *
	 * @return array<int, array<string, mixed>> 带 depth 的有序行
	 */
	public function order(): array {
		foreach ( $this->rowsById as $id => $row ) {
			if ( isset( $this->excludedIds[ $id ] ) ) {
				continue;
			}
			$parent = (int) $row['parent'];
			$isRoot = $parent === 0 || ! isset( $this->rowsById[ $parent ] );
			if ( $isRoot || isset( $this->excludedIds[ $parent ] ) ) {
				$this->appendBranch( $id, 0 );
			}
		}

		// 兜底：已有环上的残余节点补到末尾，保证不丢数据。
		foreach ( array_keys( $this->rowsById ) as $id ) {
			if ( ! isset( $this->visitedIds[ $id ] ) && ! isset( $this->excludedIds[ $id ] ) ) {
				$this->appendBranch( $id, 0 );
			}
		}

		return $this->orderedRows;
	}

	/**
	 * 建 term_id 索引与父子映射；parent 指向不存在的行时视为根层。
	 * @param array<int, array<string, mixed>> $rows term 行列表
	 * @return void 无返回值
	 */
	private function indexRows( array $rows ): void {
		foreach ( $rows as $row ) {
			$this->rowsById[ (int) $row['term_id'] ] = $row;
		}
		foreach ( $this->rowsById as $id => $row ) {
			$parent = (int) $row['parent'];
			if ( $parent > 0 && isset( $this->rowsById[ $parent ] ) ) {
				$this->childrenByParent[ $parent ][] = $id;
			}
		}
	}

	/**
	 * 收集排除节点及其全部后代。
	 * @param int $rootId 排除起的 term_id
	 * @return void 无返回值
	 */
	private function collectSubtree( int $rootId ): void {
		$stack = array( $rootId );

		while ( $stack !== array() ) {
			$id = array_pop( $stack );
			if ( isset( $this->excludedIds[ $id ] ) ) {
				continue;
			}
			$this->excludedIds[ $id ] = true;
			foreach ( $this->childrenByParent[ $id ] ?? array() as $childId ) {
				$stack[] = $childId;
			}
		}
	}

	/**
	 * 深度优先追加一个分支及其后代。
	 * @param int $termId 当前节点 term_id
	 * @param int $depth  当前层级深度
	 * @return void 无返回值
	 */
	private function appendBranch( int $termId, int $depth ): void {
		if ( isset( $this->visitedIds[ $termId ] ) ) {
			return;
		}
		if ( ! isset( $this->rowsById[ $termId ] ) || isset( $this->excludedIds[ $termId ] ) ) {
			return;
		}
		$this->visitedIds[ $termId ] = true;
		$row                         = $this->rowsById[ $termId ];
		$row['depth']                = $depth;
		$this->orderedRows[]         = $row;

		foreach ( $this->childrenByParent[ $termId ] ?? array() as $childId ) {
			$this->appendBranch( $childId, $depth + 1 );
		}
	}
}
