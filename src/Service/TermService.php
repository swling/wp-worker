<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\TermRelationships;
use App\DB\Table\Terms;
use App\DB\Table\TermTaxonomy;
use App\Schema\Taxonomies;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * 分类项写入服务：term 行与 term_taxonomy 行一次建立，删除时清理关联。
 *
 * term_taxonomy.parent 存父项的 term_id（WP 语义），与名称、别名分属两张表。
 */
final class TermService extends AbstractService {
	/**
	 * 新建分类项。
	 *
	 * @param array<string, mixed> $data taxonomy、name 必填，slug、parent、description 可选
	 * @return int term_taxonomy_id
	 */
	public function create( array $data ): int {
		// terms 行与 term_taxonomy 行同事务写，后者失败时回滚前者，不留无关联行的孤儿 term。
		return $this->runInTransaction( function () use ( $data ): int {
			// 清洗入参，taxonomy 与 name 必填且分类法必须已声明。
			$taxonomy    = $this->normalizeText( $data['taxonomy'] ?? '' );
			$name        = $this->normalizeText( $data['name'] ?? '' );
			$slug        = $this->normalizeText( $data['slug'] ?? '' );
			$parent      = $this->normalizeInteger( $data['parent'] ?? 0 );
			$description = $this->normalizeText( $data['description'] ?? '' );

			if ( $taxonomy === '' || $name === '' ) {
				throw new InvalidArgumentException( 'taxonomy and name are required' );
			}
			$this->requireDeclaredTaxonomy( $taxonomy );
			$this->requireValidParent( $parent, $taxonomy, 0 );

			// slug 缺省取名称，清洗后按同分类法去重。
			$slug = $this->sanitizeSlug( $slug === '' ? $name : $slug );
			if ( $slug === '' ) {
				throw new InvalidArgumentException( 'slug is required' );
			}
			$slug = $this->buildUniqueTermSlug( $slug, $taxonomy, 0 );

			// 先写 terms 行，失败即终止。
			$termId = ( new Terms() )->insert(
				array(
					'name' => $name,
					'slug' => $slug,
				)
			);
			if ( $termId <= 0 ) {
				throw new RuntimeException( 'Failed to insert term' );
			}

			// 再写 term_taxonomy 行，携带分类法、父级与描述；失败时前者随事务回滚。
			$termTaxonomyId = ( new TermTaxonomy() )->insert(
				array(
					'term_id'     => $termId,
					'taxonomy'    => $taxonomy,
					'description' => $description,
					'parent'      => $parent,
					'count'       => 0,
				)
			);
			if ( $termTaxonomyId <= 0 ) {
				throw new RuntimeException( 'Failed to insert term taxonomy' );
			}

			return $termTaxonomyId;
		} );
	}

	/**
	 * 按名称解析分类项：已存在则复用，不存在则新建。
	 * 供文章写入时把表单里自由输入的标签转成 term_taxonomy_id，避免同一名称重复建行。
	 *
	 * @param array<string, mixed> $data taxonomy、name 必填
	 * @return int term_taxonomy_id
	 */
	public function resolveOrCreate( array $data ): int {
		$taxonomy = $this->normalizeText( $data['taxonomy'] ?? '' );
		$name     = $this->normalizeText( $data['name'] ?? '' );

		if ( $taxonomy === '' || $name === '' ) {
			throw new InvalidArgumentException( 'taxonomy and name are required' );
		}
		$this->requireDeclaredTaxonomy( $taxonomy );

		// 对齐 WP term_exists() 的顺序：先按名称清洗出的 slug 查，再按名称查，命中即复用。
		// slug 由 sanitizeSlug 统一为小写，因而同时覆盖名称大小写不同的情况。
		$terms    = new Terms();
		$slug     = $this->sanitizeSlug( $name );
		$existing = $slug === '' ? null : $terms->getBySlug( $taxonomy, $slug );
		if ( $existing === null ) {
			$existing = $terms->getByName( $taxonomy, $name );
		}
		if ( $existing !== null ) {
			return (int) $existing['term_taxonomy_id'];
		}

		return $this->create( array( 'taxonomy' => $taxonomy, 'name' => $name ) );
	}

	/**
	 * 把一组分类值解析为 term_taxonomy_id：按分类法的 hierarchical 决定值格式与解析方式。
	 * 层级分类法的值是 term_taxonomy_id，按归属过滤；非层级的值是 slug 或名称，按 WP term_exists 语义复用或新建。
	 *
	 * @param array<int, mixed> $values   分类法下的值列表
	 * @param string            $taxonomy 分类法名
	 * @return array<int, int> 解析出的关联行 ID
	 */
	public function resolveTermIds( array $values, string $taxonomy ): array {
		if ( $values === array() || $taxonomy === '' ) {
			return array();
		}

		if ( Taxonomies::isHierarchical( $taxonomy ) ) {
			return $this->filterIdsByTaxonomy( $this->normalizeIdList( $values ), $taxonomy );
		}

		$ids = array();
		foreach ( $values as $value ) {
			if ( is_string( $value ) && trim( $value ) !== '' ) {
				$ids[] = $this->resolveOrCreate( array( 'taxonomy' => $taxonomy, 'name' => $value ) );
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * 更新分类项名称、别名、分类法、父级与描述；所有字段先校验再落库。
	 *
	 * @param int                  $termTaxonomyId term_taxonomy_id
	 * @param array<string, mixed> $data           待更新字段
	 * @return int 两张表受影响行数之和
	 */
	public function update( int $termTaxonomyId, array $data ): int {
		// 两张表的更新同事务写，任一列写入失败都不留半更新状态；读值也在事务内，保证校验与落库看到同一行。
		return $this->runInTransaction( function () use ( $termTaxonomyId, $data ): int {
			// 目标关联行不存在直接拒绝，取出的 term_id 与 taxonomy 供后续复用。
			$termTaxonomies = new TermTaxonomy();
			$relation       = $termTaxonomies->get( $termTaxonomyId );
			$this->requireExistingRelation( $relation );

			$termId   = (int) $relation['term_id'];
			$taxonomy = (string) $relation['taxonomy'];
			if ( array_key_exists( 'taxonomy', $data ) ) {
				$taxonomy = $this->normalizeText( $data['taxonomy'] );
				if ( $taxonomy === '' ) {
					throw new InvalidArgumentException( 'taxonomy cannot be empty' );
				}
				$this->requireDeclaredTaxonomy( $taxonomy );
			}

			// 父级按最终分类法校验，禁止把父级设为自身或自己的后代。
			$taxonomyData = array();
			if ( array_key_exists( 'parent', $data ) ) {
				$parent = $this->normalizeInteger( $data['parent'] );
				$this->requireValidParent( $parent, $taxonomy, $termId );
				$taxonomyData['parent'] = $parent;
			}
			if ( array_key_exists( 'description', $data ) ) {
				$taxonomyData['description'] = $this->normalizeText( $data['description'] );
			}

			$termData = array();
			if ( array_key_exists( 'name', $data ) ) {
				$termData['name'] = $this->normalizeText( $data['name'] );
			}
			if ( array_key_exists( 'slug', $data ) ) {
				$slug = $this->sanitizeSlug( (string) $data['slug'] );
				if ( $slug === '' ) {
					throw new InvalidArgumentException( 'slug is required' );
				}
				$termData['slug'] = $this->buildUniqueTermSlug( $slug, $taxonomy, $termTaxonomyId );
			}

			$affected = 0;
			if ( $taxonomy !== (string) $relation['taxonomy'] ) {
				$affected += $termTaxonomies->update( array( 'taxonomy' => $taxonomy ), array( 'term_taxonomy_id' => $termTaxonomyId ) );
			}
			if ( $taxonomyData !== array() ) {
				$affected += $termTaxonomies->update( $taxonomyData, array( 'term_taxonomy_id' => $termTaxonomyId ) );
			}
			if ( $termData !== array() ) {
				$affected += ( new Terms() )->update( $termData, array( 'term_id' => $termId ) );
			}

			return $affected;
		} );
	}

	/**
	 * 删除分类项及其对象关联，层级分类的子项上移一级，无其它分类法共用时一并删除 term 行。
	 *
	 * @param int $termTaxonomyId term_taxonomy_id
	 * @return int 删除的 term_taxonomy 行数
	 */
	public function delete( int $termTaxonomyId ): int {
		// 子项重挂、关联清理、两表删行同事务：中途失败回滚，不留下子项悬挂或文章丢关联的中间态。
		return $this->runInTransaction( function () use ( $termTaxonomyId ): int {
			$termTaxonomies = new TermTaxonomy();
			$relation       = $termTaxonomies->get( $termTaxonomyId );
			$this->requireExistingRelation( $relation );

			$termId   = (int) $relation['term_id'];
			$taxonomy = (string) $relation['taxonomy'];

			// 对齐 wp_delete_term：删除父项时，其子项的 parent 改为父项的 parent。
			if ( Taxonomies::isHierarchical( $taxonomy ) ) {
				$termTaxonomies->update(
					array( 'parent' => (int) $relation['parent'] ),
					array( 'taxonomy' => $taxonomy, 'parent' => $termId )
				);
			}

			( new TermRelationships() )->deleteByTermTaxonomy( $termTaxonomyId );
			$affected = $termTaxonomies->delete( array( 'term_taxonomy_id' => $termTaxonomyId ) );

			if ( ! $termTaxonomies->exists( array( 'term_id' => $termId ) ) ) {
				( new Terms() )->delete( array( 'term_id' => $termId ) );
			}

			return $affected;
		} );
	}

	/**
	 * 按分类法过滤 term_taxonomy_id，只保留归属于指定 taxonomy 的 ID。
	 *
	 * @param array<int, int> $ids      term_taxonomy_id 列表
	 * @param string          $taxonomy 分类法名
	 * @return array<int, int> 归属匹配的 ID 列表
	 */
	private function filterIdsByTaxonomy( array $ids, string $taxonomy ): array {
		if ( $ids === array() || $taxonomy === '' ) {
			return array();
		}

		$rows = ( new TermTaxonomy() )->queryByFieldIds(
			'term_taxonomy_id',
			$ids,
			array( 'term_taxonomy_id', 'taxonomy' )
		);

		$matched = array();
		foreach ( $rows as $row ) {
			if ( (string) $row['taxonomy'] === $taxonomy ) {
				$matched[] = (int) $row['term_taxonomy_id'];
			}
		}

		return $matched;
	}

	/**
	 * 校验分类法已在内容声明中注册。
	 *
	 * @param string $taxonomy 分类法名
	 * @return void 未声明时抛 400 可转换的参数异常
	 */
	private function requireDeclaredTaxonomy( string $taxonomy ): void {
		if ( ! Taxonomies::has( $taxonomy ) ) {
			throw new InvalidArgumentException( 'unknown taxonomy' );
		}
	}

	/**
	 * 校验父项：层级分类法才允许父级，父项须在同分类法下存在，且不能是自身或后代。
	 * 对齐 wp_insert_term / wp_update_term 的 missing_parent 与 edit-tag-form 的 exclude_tree 约束。
	 *
	 * @param int    $parent   父项 term_id，0 表示顶级
	 * @param string $taxonomy 分类法名
	 * @param int    $termId   当前项的 term_id，新建时为 0
	 * @return void 不合法时抛 400 可转换的参数异常
	 */
	private function requireValidParent( int $parent, string $taxonomy, int $termId ): void {
		if ( $parent < 0 ) {
			throw new InvalidArgumentException( 'parent must be a non-negative integer' );
		}
		if ( $parent === 0 ) {
			return;
		}
		if ( ! Taxonomies::isHierarchical( $taxonomy ) ) {
			throw new InvalidArgumentException( 'parent is not allowed for non-hierarchical taxonomy' );
		}
		if ( ( new TermTaxonomy() )->getByTermAndTaxonomy( $parent, $taxonomy ) === null ) {
			throw new InvalidArgumentException( 'Parent term does not exist' );
		}
		if ( $termId > 0 && $this->isDescendantOf( $parent, $termId, $taxonomy ) ) {
			throw new InvalidArgumentException( 'A term cannot be its own parent or descendant' );
		}
	}

	/**
	 * 沿祖先链判断候选父项是否归属于当前项的子树，防止形成层级环。
	 *
	 * @param int    $candidateParentId 候选父项 term_id
	 * @param int    $termId            当前项 term_id
	 * @param string $taxonomy          分类法名
	 * @return bool 候选父项是自身或后代返回 true
	 */
	private function isDescendantOf( int $candidateParentId, int $termId, string $taxonomy ): bool {
		$table   = new TermTaxonomy();
		$visited = array();
		$current = $candidateParentId;

		while ( $current > 0 && ! isset( $visited[ $current ] ) ) {
			if ( $current === $termId ) {
				return true;
			}
			$visited[ $current ] = true;
			$row                 = $table->getByTermAndTaxonomy( $current, $taxonomy );
			if ( $row === null ) {
				return false;
			}
			$current = (int) $row['parent'];
		}

		return false;
	}

	/**
	 * 校验目标关联行存在。
	 *
	 * @param ?array<string, mixed> $relation 关联行，不存在为 null
	 * @return void 不存在时抛 400 可转换的参数异常
	 */
	private function requireExistingRelation( ?array $relation ): void {
		if ( $relation === null ) {
			throw new InvalidArgumentException( 'Term taxonomy not found' );
		}
	}

	/**
	 * 在同一分类法下生成未被占用的 slug，冲突时追加递增后缀。
	 *
	 * @param string $slug      清洗后的 slug
	 * @param string $taxonomy  分类法名
	 * @param int    $excludeId 排除的 term_taxonomy_id，新建时为 0
	 * @return string 唯一化后的 slug
	 */
	private function buildUniqueTermSlug( string $slug, string $taxonomy, int $excludeId ): string {
		$candidate = $slug;
		$suffix    = 2;
		while ( $suffix < 100 ) {
			$existing = ( new Terms() )->getBySlug( $taxonomy, $candidate );
			if ( $existing === null ) {
				return $candidate;
			}
			if ( (int) $existing['term_taxonomy_id'] === $excludeId ) {
				return $candidate;
			}
			$candidate = $slug . '-' . $suffix;
			++$suffix;
		}

		return $candidate;
	}

	/**
	 * 经当前数据库连接执行事务，使跨表写入与删除具备原子性；嵌套调用加入外层事务。
	 * 文章写入经 resolveOrCreate() 调用 create() 时已在 PostService 事务内，这里直接并入不重开。
	 *
	 * @param Closure $action 原子执行的写操作
	 * @return mixed 闭包返回值
	 */
	private function runInTransaction( Closure $action ): mixed {
		return $GLOBALS['wpdb']->medoo()->transaction( $action );
	}
}
