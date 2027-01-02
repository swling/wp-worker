<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\TermMeta;
use App\DB\Table\TermRelationships;
use App\DB\Table\Terms;
use App\DB\Table\TermTaxonomy;
use App\Schema\Taxonomies;
use App\Service\ServiceException;
use App\Service\TermFields;
use App\Service\TermSlugGenerator;
use Closure;
use RuntimeException;
use function __;

/**
 * 分类项写入服务：term 行与 term_taxonomy 行一次建立，删除时清理关联与 termmeta。
 *
 * term_taxonomy.parent 存父项的 term_id（WP 语义），与名称、别名分属两张表。
 * 字段清洗与列宽校验在 TermFields，slug 唯一化由 TermSlugGenerator 负责，
 * 查重、父级与防环等查库裁决留在本服务。
 */
final class TermService extends AbstractService {
	/**
	 * 新建分类项。
	 *
	 * @param array<string, mixed> $data taxonomy、name 必填，slug、parent、description 可选
	 * @return int term_taxonomy_id，并发命中更早的同类项时为旧项的 term_taxonomy_id
	 */
	public function create( array $data ): int {
		// terms 行与 term_taxonomy 行同事务写，后者失败时回滚前者，不留无关联行的孤儿 term。
		return $this->runInTransaction( function () use ( $data ): int {
			// 清洗入参，taxonomy 必填且已声明，name 必填且受列宽约束。
			$taxonomy = $this->normalizeText( $data['taxonomy'] ?? '' );
			if ( $taxonomy === '' ) {
				throw TermFields::fieldValidationError( 'taxonomy', __( 'Taxonomy is required', 'wkr' ) );
			}
			$this->requireDeclaredTaxonomy( $taxonomy );

			$name = TermFields::sanitizeName( $this->normalizeText( $data['name'] ?? '' ) );

			$parent = $this->normalizeInteger( $data['parent'] ?? 0 );
			$this->requireValidParent( $parent, $taxonomy, 0 );

			$description = $this->normalizeText( $data['description'] ?? '' );

			// slug 缺省或清洗后为空时回落取名称；explicit 标记保持为显式传入且清洗出值的 slug。
			$slug         = TermFields::sanitizeSlug( $this->normalizeText( $data['slug'] ?? '' ) );
			$slugProvided = $slug !== '';
			if ( $slug === '' ) {
				$slug = TermFields::sanitizeSlug( $name );
			}

			// 对齐 wp_insert_term：同层级（同父级）已有同名项时拒绝，只有显式给出另一个未被占用的 slug 才允许并存。
			$nameMatch = ( new Terms() )->getByNameInParent( $taxonomy, $name, $parent );
			if ( $nameMatch !== null ) {
				$slugTaken = $slug !== '' && ( new Terms() )->getBySlug( $taxonomy, $slug ) !== null;
				if ( ! $slugProvided || (string) $nameMatch['slug'] === $slug || $slugTaken ) {
					$message = __( 'Term already exists', 'wkr' );
					throw new ServiceException( 'term_exists', $message, 422, array( 'name' => $message ) );
				}
			}

			// 同分类法内按列宽截断并追加后缀去重；slug 仍为空（名称全是标点等）时留空，拿到 term_id 后回填。
			$storedSlug = $slug === '' ? '' : ( new TermSlugGenerator() )->buildUniqueSlug( $slug, $taxonomy );

			// 先写 terms 行，失败即终止。
			$termId = ( new Terms() )->insert(
				array(
					'name' => $name,
					'slug' => $storedSlug,
				)
			);
			if ( $termId <= 0 ) {
				throw new RuntimeException( 'Failed to insert term' );
			}

			// 对齐 wp_insert_term：清洗不出 slug 时用 term_id 作为 slug，保证分类项仍可生成访问路径。
			if ( $storedSlug === '' ) {
				( new Terms() )->update( array( 'slug' => (string) $termId ), array( 'term_id' => $termId ) );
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

			// 落库后的最终 slug（清洗不出 slug 时已回填为 term_id），供置信查重比对。
			$finalSlug = $storedSlug === '' ? (string) $termId : $storedSlug;

			// 对齐 wp_insert_term 的置信查重：并发请求可能各自通过前置查重并写入同一 slug，
			// 本次写入若晚于已提交的同类项，删掉本次两行并复用旧项，不留下重复分类项。
			$older = ( new Terms() )->getOlderSlugMatch( $taxonomy, $finalSlug, $termId );
			if ( $older !== null ) {
				( new TermTaxonomy() )->delete( array( 'term_taxonomy_id' => $termTaxonomyId ) );
				( new Terms() )->delete( array( 'term_id' => $termId ) );
				return (int) $older['term_taxonomy_id'];
			}

			return $termTaxonomyId;
		} );
	}

	/**
	 * 按 term_taxonomy_id 读取分类项的标识与当前别名，供写动作组装响应。
	 * 别名经清洗、去重或并发复用后可能与提交值不同，须读库取得；
	 * 记录已被并发删除时回落 term_id 为 0、slug 为空串。
	 *
	 * @param int $termTaxonomyId 目标关联行 ID
	 * @return array<string, mixed> term_id、term_taxonomy_id 与落库后的 slug
	 */
	public function getTerm( int $termTaxonomyId ): array {
		$relation = ( new TermTaxonomy() )->get( $termTaxonomyId );
		if ( $relation === null ) {
			return array( 'term_id' => 0, 'term_taxonomy_id' => $termTaxonomyId, 'slug' => '' );
		}

		$term = ( new Terms() )->get( (int) $relation['term_id'] );

		return array(
			'term_id'          => (int) $relation['term_id'],
			'term_taxonomy_id' => $termTaxonomyId,
			'slug'             => (string) ( $term['slug'] ?? '' ),
		);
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
		if ( $taxonomy === '' ) {
			throw TermFields::fieldValidationError( 'taxonomy', __( 'Taxonomy is required', 'wkr' ) );
		}
		$this->requireDeclaredTaxonomy( $taxonomy );

		$name = TermFields::sanitizeName( $this->normalizeText( $data['name'] ?? '' ) );

		// 对齐 WP term_exists() 的顺序：先按名称清洗出的 slug 查，再按名称查，命中即复用。
		// slug 由 TermFields::sanitizeSlug 统一为小写，因而同时覆盖名称大小写不同的情况。
		$terms    = new Terms();
		$slug     = TermFields::sanitizeSlug( $name );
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
	 * 更新分类项名称、别名、父级与描述；所有字段先校验再落库，分类法不可通过更新迁移。
	 *
	 * @param int                  $termTaxonomyId term_taxonomy_id
	 * @param array<string, mixed> $data           待更新字段
	 * @return int 两张表受影响行数之和，无变化时为 0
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

			// taxonomy 决定内容类型绑定与父级作用域，只在创建时确定；编辑表单原样回传同值时按未改处理。
			if ( array_key_exists( 'taxonomy', $data ) && $this->normalizeText( $data['taxonomy'] ) !== $taxonomy ) {
				throw new ServiceException( 'cannot_change_taxonomy', __( 'Taxonomy cannot be changed', 'wkr' ) );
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
				$termData['name'] = TermFields::sanitizeName( $this->normalizeText( $data['name'] ) );
			}
			if ( array_key_exists( 'slug', $data ) ) {
				// 对齐 wp_update_term：显式改 slug 撞车直接拒绝，不静默追加后缀。
				$slug     = TermFields::requireSlug( (string) $data['slug'] );
				$existing = ( new Terms() )->getBySlug( $taxonomy, $slug );
				if ( $existing !== null && (int) $existing['term_taxonomy_id'] !== $termTaxonomyId ) {
					$message = __( 'Slug already in use', 'wkr' );
					throw new ServiceException( 'duplicate_term_slug', $message, 422, array( 'slug' => $message ) );
				}
				$termData['slug'] = $slug;
			}

			// 改名或换父后与同父级项重名则拒绝，保持与新建侧一致的层级重名约束；
			// 更新即使同时回传独立 slug 也不放行，排除自身以免改名大小写被误判。
			if ( isset( $termData['name'] ) || isset( $taxonomyData['parent'] ) ) {
				$finalParent = $taxonomyData['parent'] ?? (int) $relation['parent'];
				$finalName   = $termData['name'] ?? (string) ( ( new Terms() )->get( $termId )['name'] ?? '' );
				if ( ( new Terms() )->getByNameInParent( $taxonomy, $finalName, $finalParent, $termId ) !== null ) {
					$message = __( 'Term already exists', 'wkr' );
					throw new ServiceException( 'term_exists', $message, 422, array( 'name' => $message ) );
				}
			}

			$affected = 0;
			if ( $taxonomyData !== array() ) {
				$affected += $termTaxonomies->update( $taxonomyData, array( 'term_taxonomy_id' => $termTaxonomyId ) );
			}
			if ( $termData !== array() ) {
				$affected += ( new Terms() )->update( $termData, array( 'term_id' => $termId ) );
			}

			// 对齐 create() 的置信查重：并发把不同项改成同一 slug 时，前置查重各自通过、写后才会看到对方，
			// 此时后写入者回滚并拒绝，保证同分类法内 slug 仍唯一。
			if ( isset( $termData['slug'] ) ) {
				$other = ( new Terms() )->getOtherSlugMatch( $taxonomy, $termData['slug'], $termId );
				if ( $other !== null ) {
					$message = __( 'Slug already in use', 'wkr' );
					throw new ServiceException( 'duplicate_term_slug', $message, 422, array( 'slug' => $message ) );
				}
			}

			return $affected;
		} );
	}

	/**
	 * 删除分类项及其对象关联，层级分类的子项上移一级，termmeta 与 term 行一并清理。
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

			// term 行与 term_taxonomy 一对一（不再有跨分类法共享 term），无其它分类法可共用，termmeta 与 term 行直接删。
			( new TermMeta() )->delete( array( 'term_id' => $termId ) );
			( new Terms() )->delete( array( 'term_id' => $termId ) );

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
	 * @return void 未声明时抛 400 unknown_taxonomy 的 ServiceException
	 */
	private function requireDeclaredTaxonomy( string $taxonomy ): void {
		if ( ! Taxonomies::has( $taxonomy ) ) {
			throw new ServiceException( 'unknown_taxonomy', __( 'Unknown taxonomy', 'wkr' ) );
		}
	}

	/**
	 * 校验父项：层级分类法才允许父级，父项须在同分类法下存在，且不能是自身或后代。
	 * 对齐 wp_insert_term / wp_update_term 的 missing_parent 与 edit-tag-form 的 exclude_tree 约束。
	 *
	 * @param int    $parent   父项 term_id，0 表示顶级
	 * @param string $taxonomy 分类法名
	 * @param int    $termId   当前项的 term_id，新建时为 0
	 * @return void 不合法时抛 ServiceException：负数为 422 字段错误，其余为 400 业务裁决
	 */
	private function requireValidParent( int $parent, string $taxonomy, int $termId ): void {
		if ( $parent < 0 ) {
			throw TermFields::fieldValidationError( 'parent', __( 'Parent must be a non-negative integer', 'wkr' ) );
		}
		if ( $parent === 0 ) {
			return;
		}
		if ( ! Taxonomies::isHierarchical( $taxonomy ) ) {
			throw new ServiceException( 'parent_not_allowed', __( 'Parent is not allowed for non-hierarchical taxonomy', 'wkr' ) );
		}
		if ( ( new TermTaxonomy() )->getByTermAndTaxonomy( $parent, $taxonomy ) === null ) {
			throw new ServiceException( 'parent_not_found', __( 'Parent term does not exist', 'wkr' ) );
		}
		if ( $termId > 0 && $this->isDescendantOf( $parent, $termId, $taxonomy ) ) {
			throw new ServiceException( 'parent_cycle', __( 'A term cannot be its own parent or descendant', 'wkr' ) );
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
	 * @return void 不存在时抛 400 term_not_found 的 ServiceException
	 */
	private function requireExistingRelation( ?array $relation ): void {
		if ( $relation === null ) {
			throw new ServiceException( 'term_not_found', __( 'Term not found', 'wkr' ) );
		}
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
