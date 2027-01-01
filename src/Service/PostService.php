<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\PostMeta;
use App\DB\Table\Posts;
use App\DB\Table\TermRelationships;
use App\DB\Table\TermTaxonomy;
use App\Service\ServiceException;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use function __;
use function maybe_unserialize;
use function update_post_meta;

/**
 * 文章写入服务：一次写入覆盖 post 核心列、postmeta 与 term 关联。
 *
 * 只接收 PostWriteData 值对象，不判权限、不做流程控制（status / 发布判定在动作层）、
 * 不组 HTTP 响应；实体不存在抛 ServiceException（预期业务裁决），写入失败抛 RuntimeException，
 * 必填字段缺失抛 InvalidArgumentException。
 * 字段清洗（trim / 整数强转 / 白名单）已在值对象构造时完成，本类只读属性并落库。
 */
final class PostService extends AbstractService {

	/**
	 * 新建文章及其 meta、term 关联。
	 *
	 * @param PostWriteData $data post 字段，meta 与 term_ids / terms 为可选属性
	 * @return int 新文章 ID
	 */
	public function create( PostWriteData $data ): int {
		// 主表、meta 与 term 在同一事务里写，附属数据失败时一并回滚主表。
		return $this->runInTransaction( function () use ( $data ): int {
			// 补默认值后校验必填项，标题为空直接拒绝。
			$postData = $this->normalizePostData( $data, true );
			if ( ( $postData['post_title'] ?? '' ) === '' ) {
				throw new InvalidArgumentException( 'post_title is required' );
			}

			// 用提交名或标题做 slug，再按类型与父级去重。
			$slug = $this->sanitizeSlug( $postData['post_name'] ?? $postData['post_title'] );
			if ( $slug === '' ) {
				$slug = uniqid();
			}
			$postType = (string) ( $postData['post_type'] ?? 'post' );
			$parent   = (int) ( $postData['post_parent'] ?? 0 );
			$postData['post_name'] = $this->buildUniquePostSlug( $slug, $postType, $parent, 0 );

			// 主表落库失败即终止，避免留下没有正文的孤儿附属数据。
			$postId = ( new Posts() )->insert( $postData );
			if ( $postId <= 0 ) {
				throw new RuntimeException( 'Failed to insert post' );
			}

			// 主表成功后再写附属数据；null 分区跳过、term 分区按名称或 ID 解析。
			$this->writeMeta( $postId, $data->meta );
			$this->writeTerms( $postId, $data );

			return $postId;
		} );
	}

	/**
	 * 取当前用户可用的编辑草稿（对齐 wnd 的 Wnd_Post::get_draft 三级策略）：
	 * 1. 复用当前用户最早一篇 auto-draft，重置标题；
	 * 2. 无则接管其它用户超过一天未编辑的 auto-draft，重置归属并清空其全部 meta；
	 * 3. 全站无可用草稿时新建一篇 auto-draft。
	 * 只做草稿的查、接管、建；写入许可与类型白名单的门禁由调用方（HTTP 侧）先行裁决。
	 *
	 * @param int    $userId   草稿归属的用户 ID
	 * @param string $postType 内容类型
	 * @return int 草稿文章 ID
	 */
	public function getDraft( int $userId, string $postType ): int {
		// 查草稿、接管归属、清 meta 与新建在同一事务里，任一步失败都不留半接管状态。
		return $this->runInTransaction( function () use ( $userId, $postType ): int {
			$posts = new Posts();

			// 策略一：复用当前用户最早的 auto-draft，只重置标题。
			$own = $posts->select(
				array(
					'post_status' => 'auto-draft',
					'post_type'   => $postType,
					'post_author' => $userId,
					'ORDER'       => array( 'ID' => 'ASC' ),
					'LIMIT'       => 1,
				),
				array( 'ID' )
			);

			if ( $own !== array() ) {
				$postId = (int) $own[0]['ID'];
				$posts->update( array( 'post_title' => 'Auto-draft', 'post_author' => $userId ), array( 'ID' => $postId ) );

				return $postId;
			}

			// 策略二：接管他人超过一天未编辑的草稿，改归属并清空其全部 meta。
			$cutoff = date( 'Y-m-d H:i:s', time() - 86400 );
			$stale = $posts->select(
				array(
					'post_status'      => 'auto-draft',
					'post_type'        => $postType,
					'post_modified[<]' => $cutoff,
					'ORDER'            => array( 'ID' => 'ASC' ),
					'LIMIT'            => 1,
				),
				array( 'ID' )
			);

			if ( $stale !== array() ) {
				$postId = (int) $stale[0]['ID'];
				$posts->update( array( 'post_title' => 'Auto-draft', 'post_author' => $userId ), array( 'ID' => $postId ) );

				// 复用这篇 auto-draft 前清掉它的全部 meta，一次按 post_id 批量删除。
				( new PostMeta() )->delete( array( 'post_id' => $postId ) );

				return $postId;
			}

			// 策略三：全站无可用草稿，新建一篇 auto-draft。
			$postData = $this->normalizePostData(
				PostWriteData::createFromFields(
					array(
						'post_title'  => 'Auto-draft',
						'post_type'   => $postType,
						'post_author' => $userId,
						'post_status' => 'auto-draft',
					)
				),
				true
			);
			$postData['post_name'] = $this->buildUniquePostSlug( uniqid(), $postType, 0, 0 );

			$postId = $posts->insert( $postData );
			if ( $postId <= 0 ) {
				throw new RuntimeException( 'Failed to insert post' );
			}

			return $postId;
		} );
	}

	/**
	 * 更新文章核心列；meta 与 term 只在传入对应键时改写。
	 *
	 * @param int           $postId   文章 ID
	 * @param PostWriteData $data     待更新字段
	 * @param ?array        $existing 调用方已读出的文章行（如动作层为权限判断读过）；
	 *                                缺省时由本方法自查，避免同一请求重复查询
	 * @return int posts 表受影响行数
	 */
	public function update( int $postId, PostWriteData $data, ?array $existing = null ): int {
		// 主表与 meta / term 在同一事务里写，附属数据失败时一并回滚主表。
		return $this->runInTransaction( function () use ( $postId, $data, $existing ): int {
			// 原文可由调用方带入复用，缺省时自查，避免同一请求重复查询。
			$posts    = new Posts();
			$existing ??= $posts->get( $postId );
			if ( $existing === null ) {
				throw new ServiceException( 'post_not_found', __( 'Post not found', 'wkr' ) );
			}

			// 有核心列更新时补修改时间，slug 变更后按类型与父级重新去重。
			$postData = $this->normalizePostData( $data, false );
			if ( $postData !== array() ) {
				if ( ! array_key_exists( 'post_modified', $postData ) ) {
					$postData['post_modified'] = date( 'Y-m-d H:i:s' );
				}
				if ( ! array_key_exists( 'post_modified_gmt', $postData ) ) {
					$postData['post_modified_gmt'] = gmdate( 'Y-m-d H:i:s' );
				}
			}
			if ( array_key_exists( 'post_name', $postData ) ) {
				$slug = $this->sanitizeSlug( $postData['post_name'] );
				if ( $slug !== '' ) {
					$postType = (string) ( $postData['post_type'] ?? $existing['post_type'] );
					$parent   = (int) ( $postData['post_parent'] ?? $existing['post_parent'] );
					$postData['post_name'] = $this->buildUniquePostSlug( $slug, $postType, $parent, $postId );
				}
			}

			// 核心列落库，无列变更时不碰主表。
			$affected = $postData === array() ? 0 : $posts->update( $postData, array( 'ID' => $postId ) );

			// 附属数据按分区独立处理，null 表示本次不动。
			if ( $data->meta !== null ) {
				$this->writeMeta( $postId, $data->meta );
			}
			if ( $data->termIds !== null || $data->terms !== null ) {
				$this->writeTerms( $postId, $data );
			}

			return $affected;
		} );
	}

	/**
	 * 删除文章并清理其 meta 与 term 关联。
	 *
	 * @param int $postId 文章 ID
	 * @return int 删除的文章行数
	 */
	public function delete( int $postId ): int {
		// 主表与 meta / term 清理在同一事务里，中途失败不留已删主表、残留关联的半成品。
		return $this->runInTransaction( function () use ( $postId ): int {
			$posts = new Posts();
			if ( $posts->get( $postId ) === null ) {
				throw new ServiceException( 'post_not_found', __( 'Post not found', 'wkr' ) );
			}

			// 先记下关联 ID，再清 meta 与关联，最后按旧 ID 刷新 term 计数。
			$termTaxonomyIds = $this->getTermTaxonomyIds( $postId );
			( new PostMeta() )->delete( array( 'post_id' => $postId ) );
			( new TermRelationships() )->deleteByObject( $postId );
			$this->refreshTermCounts( $termTaxonomyIds );

			return $posts->delete( array( 'ID' => $postId ) );
		} );
	}

	/**
	 * 把已发布内容的编辑保存为待审 revision：同原文只保留一条，重复编辑覆盖最新那条。
	 *
	 * 对齐 wnd 的 Wnd_Insert_Post::should_be_update_reversion：普通用户改已发布内容落 pending 时，
	 * 正文不直接覆盖原文，而是写进 post_type=revision、post_parent=原文 的副本，等审核通过再恢复。
	 * 副本的作者沿用原文，保证对象级 edit_post 判断与原文一致。
	 *
	 * @param int           $sourcePostId 原文 ID
	 * @param PostWriteData $data         待写入的正文与 meta / term
	 * @param ?array        $existing     调用方已读出的原文行，避免重复查询
	 * @return int revision ID
	 */
	public function saveRevision( int $sourcePostId, PostWriteData $data, ?array $existing = null ): int {
		// 查副本与写入在同一事务里，避免查到副本后写入失败留下半更新状态。
		return $this->runInTransaction( function () use ( $sourcePostId, $data, $existing ): int {
			// 原文可由调用方带入复用，副本作者沿用原文以保持对象级权限判断一致。
			$source = $existing ?? ( new Posts() )->get( $sourcePostId );
			if ( $source === null ) {
				throw new ServiceException( 'post_not_found', __( 'Post not found', 'wkr' ) );
			}

			// 正文取提交值、缺省回落原文，状态固定 pending、父级指向原文。
			$revisionFields = array(
				'post_author'  => (int) $source['post_author'],
				'post_title'   => $data->postTitle ?? $source['post_title'],
				'post_content' => $data->postContent ?? $source['post_content'],
				'post_excerpt' => $data->postExcerpt ?? $source['post_excerpt'],
				'post_status'  => 'pending',
				'post_parent'  => $sourcePostId,
				'post_type'    => 'revision',
				'post_name'    => uniqid(),
			);

			// 只有调用方确实带了分区才透传，避免 null 被 update() 当成清空指令。
			if ( $data->meta !== null ) {
				$revisionFields['meta'] = $data->meta;
			}
			if ( $data->terms !== null ) {
				$revisionFields['terms'] = $data->terms;
			}
			$revisionData = PostWriteData::createFromFields( $revisionFields );

			// 同原文只留一条 pending 副本：有则覆盖最新那条，无则新建。
			$revisionId = $this->findLatestRevisionId( $sourcePostId );
			if ( $revisionId > 0 ) {
				$this->update( $revisionId, $revisionData );

				return $revisionId;
			}

			return $this->create( $revisionData );
		} );
	}

	/**
	 * 审核通过：把 revision 的正文、meta、分类恢复到原文，再删除 revision。
	 *
	 * 对齐 wnd 的 Wnd_Post::restore_post_revision：正文、meta 与分类一并恢复；
	 * 分类按 term_taxonomy_id 整组替换，删除副本时一并由 PostService::delete 清理关联。
	 *
	 * @param int    $revisionId revision ID
	 * @param string $status     恢复后原文状态
	 * @return int 原文 ID
	 */
	public function restoreRevision( int $revisionId, string $status ): int {
		// 恢复原文与删除副本在同一事务里，避免恢复成功但副本残留导致重复审核。
		return $this->runInTransaction( function () use ( $revisionId, $status ): int {
			// 先校验副本类型，再从 parent 定位原文并确认存在。
			$revision = ( new Posts() )->get( $revisionId );
			if ( $revision === null || (string) $revision['post_type'] !== 'revision' ) {
				throw new ServiceException( 'revision_not_found', __( 'Revision not found', 'wkr' ) );
			}

			$sourcePostId = (int) $revision['post_parent'];
			$source       = ( new Posts() )->get( $sourcePostId );
			if ( $source === null ) {
				throw new ServiceException( 'post_not_found', __( 'Post not found', 'wkr' ) );
			}

			// 正文、meta、分类整组取自副本，状态由调用方指定。
			$data = PostWriteData::createFromFields(
				array(
					'post_title'        => $revision['post_title'],
					'post_content'      => $revision['post_content'],
					'post_excerpt'      => $revision['post_excerpt'],
					'post_status'       => $status,
					'meta'              => $this->loadRevisionMeta( $revisionId ),
					'term_ids'          => $this->getTermTaxonomyIds( $revisionId ),
				)
			);
			// 恢复原文后删除副本，其 meta 与关联由 delete 一并清理。
			$this->update( $sourcePostId, $data, $source );
			$this->delete( $revisionId );

			return $sourcePostId;
		} );
	}

	/**
	 * 取原文最新一条待审副本，没有返回 0。
	 *
	 * 编辑装载据此拦下原文，提示改去编辑副本；插件 wnd_get_revision_id 同口径。
	 *
	 * @param int $sourcePostId 原文 ID
	 * @return int revision ID，无副本为 0
	 */
	public function findLatestRevisionId( int $sourcePostId ): int {
		$rows = ( new Posts() )->select(
			array(
				'post_parent' => $sourcePostId,
				'post_type'   => 'revision',
				'ORDER'       => array( 'ID' => 'DESC' ),
				'LIMIT'       => 1,
			),
			array( 'ID' )
		);

		return $rows === array() ? 0 : (int) $rows[0]['ID'];
	}

	/**
	 * 读取 revision 全部 meta。
	 * @param int $revisionId revision ID
	 * @return array<string, mixed> meta 键到值的映射
	 */
	private function loadRevisionMeta( int $revisionId ): array {
		$rows = ( new PostMeta() )->row->select( array( 'post_id' => $revisionId ), array( 'meta_key', 'meta_value' ) );

		$meta = array();
		foreach ( $rows as $row ) {
			$key = (string) $row['meta_key'];
			$meta[ $key ] = maybe_unserialize( $row['meta_value'] );
		}

		return $meta;
	}

	/**
	 * 经当前数据库连接执行事务，使主表与附属数据写入具备原子性；嵌套调用加入外层事务。
	 *
	 * @param Closure $action 原子执行的写操作
	 * @return mixed 闭包返回值
	 */
	private function runInTransaction( Closure $action ): mixed {
		return $GLOBALS['wpdb']->medoo()->transaction( $action );
	}

	/**
	 * 取值对象的核心列；字段清洗已在值对象构造时完成，这里只补新建默认值。
	 *
	 * @param PostWriteData $data     写入数据
	 * @param bool          $isCreate 是否为新建
	 * @return array<string, string|int> 可写入 posts 表的字段
	 */
	private function normalizePostData( PostWriteData $data, bool $isCreate ): array {
		$result = $data->buildPostColumns();

		// 清洗已在值对象完成，这里只补新建时才需要的默认值。
		if ( $isCreate ) {
			// 状态与类型缺省为 pending / post。
			if ( ! array_key_exists( 'post_status', $result ) ) {
				$result['post_status'] = 'pending';
			}
			if ( ! array_key_exists( 'post_type', $result ) ) {
				$result['post_type'] = 'post';
			}

			// 四个时间列统一取当前时刻，本地与 GMT 各一对。
			$now = date( 'Y-m-d H:i:s' );
			$gmt = gmdate( 'Y-m-d H:i:s' );
			if ( ( $result['post_date'] ?? '' ) === '' ) {
				$result['post_date'] = $now;
			}
			if ( ( $result['post_date_gmt'] ?? '' ) === '' ) {
				$result['post_date_gmt'] = $gmt;
			}
			if ( ( $result['post_modified'] ?? '' ) === '' ) {
				$result['post_modified'] = $now;
			}
			if ( ( $result['post_modified_gmt'] ?? '' ) === '' ) {
				$result['post_modified_gmt'] = $gmt;
			}
		}

		return $result;
	}

	/**
	 * 写入文章 meta：其值由 Meta 表类负责序列化。
	 *
	 * @param int                  $postId 文章 ID
	 * @param ?array<string, mixed> $meta   键到值的映射
	 * @return void 无返回值
	 */
	private function writeMeta( int $postId, ?array $meta ): void {
		if ( $meta === null ) {
			return;
		}

		foreach ( $meta as $key => $value ) {
			if ( is_string( $key ) && $key !== '' ) {
				update_post_meta( $postId, $key, $value );
			}
		}
	}

	/**
	 * 写入文章分类关联：接受已解析的关联 ID 列表，或按分类法分组的值列表。
	 * 分组值按 hierarchical 分流：层级分类法的值当 ID 按归属过滤，非层级的值当 slug 或名称复用或新建。
	 *
	 * @param int           $postId 文章 ID
	 * @param PostWriteData $data   写入数据
	 * @return void 无返回值
	 */
	private function writeTerms( int $postId, PostWriteData $data ): void {
		// 两类输入：已解析的关联 ID、按分类法分组的值。
		$termInput       = $data->getTermInput();
		$termTaxonomyIds = $this->normalizeIdList( $termInput['termIds'] );
		$terms           = $termInput['terms'];

		// 分组值交由 TermService 按分类法的值格式解析为关联 ID。
		if ( is_array( $terms ) ) {
			$termService = new TermService();
			foreach ( $terms as $taxonomy => $values ) {
				$termTaxonomyIds = array_merge( $termTaxonomyIds, $termService->resolveTermIds( (array) $values, (string) $taxonomy ) );
			}
		}

		// 关联集合未变化时跳过整段替换，避免无意义的 DELETE / INSERT 与 count 刷新。
		$oldIds = $this->getTermTaxonomyIds( $postId );
		$newIds = array_values( array_unique( $termTaxonomyIds ) );

		$oldSorted = $oldIds;
		sort( $oldSorted );
		$newSorted = $newIds;
		sort( $newSorted );

		if ( $oldSorted === $newSorted ) {
			return;
		}

		// 整组替换关联，并刷新新旧两侧受影响 term 的计数。
		( new TermRelationships() )->replaceTerms( $postId, $newIds );
		$this->refreshTermCounts( array_merge( $oldIds, $newIds ) );
	}

	/**
	 * 按同一类型与父级生成未被占用的 slug，冲突时追加递增后缀。
	 *
	 * @param string $slug      清洗后的 slug
	 * @param string $postType  内容类型
	 * @param int    $parent    父文章 ID
	 * @param int    $excludeId 排除的文章 ID，新建时为 0
	 * @return string 唯一化后的 slug
	 */
	private function buildUniquePostSlug( string $slug, string $postType, int $parent, int $excludeId ): string {
		if ( $slug === '' ) {
			return '';
		}

		$candidate = $slug;
		$suffix    = 2;
		while ( $suffix < 100 ) {
			if ( ! $this->postSlugExists( $candidate, $postType, $parent, $excludeId ) ) {
				return $candidate;
			}
			$candidate = $slug . '-' . $suffix;
			++$suffix;
		}

		return $candidate;
	}

	/**
	 * 查询同类型、同父级下是否存在指定 slug。
	 *
	 * @param string $slug      待检查的 slug
	 * @param string $postType  内容类型
	 * @param int    $parent    父文章 ID
	 * @param int    $excludeId 排除的文章 ID，0 表示不排除
	 * @return bool 已被占用返回 true
	 */
	private function postSlugExists( string $slug, string $postType, int $parent, int $excludeId ): bool {
		$where = array(
			'post_name'   => $slug,
			'post_type'   => $postType,
			'post_parent' => $parent,
		);
		if ( $excludeId > 0 ) {
			$where['ID[!]'] = $excludeId;
		}

		return ( new Posts() )->count( $where ) > 0;
	}

	/**
	 * 取文章当前的分类关联 ID。
	 *
	 * @param int $postId 文章 ID
	 * @return array<int, int> term_taxonomy_id 列表
	 */
	private function getTermTaxonomyIds( int $postId ): array {
		$rows = ( new TermRelationships() )->select( array( 'object_id' => $postId ), array( 'term_taxonomy_id' ) );

		return array_map( static fn ( array $row ): int => (int) $row['term_taxonomy_id'], $rows );
	}

	/**
	 * 按实际关联行数刷新 term_taxonomy.count，覆盖新增与移除的两侧。
	 *
	 * @param array<int, int> $termTaxonomyIds 受影响的 term_taxonomy_id 列表
	 * @return void 无返回值
	 */
	private function refreshTermCounts( array $termTaxonomyIds ): void {
		$termTaxonomyIds = array_values( array_unique( array_filter( $termTaxonomyIds ) ) );
		if ( $termTaxonomyIds === array() ) {
			return;
		}

		$counts = ( new TermRelationships() )->countsByTermTaxonomies( $termTaxonomyIds );
		$table  = new TermTaxonomy();
		foreach ( $termTaxonomyIds as $termTaxonomyId ) {
			$table->update( array( 'count' => $counts[ $termTaxonomyId ] ?? 0 ), array( 'term_taxonomy_id' => $termTaxonomyId ) );
		}
	}
}
