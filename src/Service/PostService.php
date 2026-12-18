<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\PostMeta;
use App\DB\Table\Posts;
use App\DB\Table\TermRelationships;
use App\DB\Table\TermTaxonomy;
use InvalidArgumentException;
use LogicException;
use function maybe_unserialize;

/**
 * 文章写入服务：一次写入覆盖 post 核心列、postmeta 与 term 关联。
 *
 * 只接收清洗前的字段数组，不判权限、不做流程控制（status / 发布判定在动作层）、
 * 不组 HTTP 响应；实体不存在与写入失败抛 LogicException，必填字段缺失抛 InvalidArgumentException。
 */
final class PostService extends AbstractService {
	/** @var array<int, string> */
	private const POST_COLUMNS = array(
		'post_author',
		'post_date',
		'post_date_gmt',
		'post_content',
		'post_title',
		'post_excerpt',
		'post_status',
		'post_password',
		'post_name',
		'post_modified',
		'post_modified_gmt',
		'post_parent',
		'menu_order',
		'post_type',
		'post_mime_type',
	);

	/** @var array<int, string> */
	private const INTEGER_COLUMNS = array( 'post_author', 'post_parent', 'menu_order' );

	/**
	 * 新建文章及其 meta、term 关联。
	 *
	 * @param array<string, mixed> $data post 字段，meta 与 term_taxonomy_ids / terms 为可选键
	 * @return int 新文章 ID
	 */
	public function create( array $data ): int {
		$postData = $this->normalizePostData( $data, true );
		if ( ( $postData['post_title'] ?? '' ) === '' ) {
			throw new InvalidArgumentException( 'post_title is required' );
		}

		$slug = $this->sanitizeSlug( $postData['post_name'] ?? $postData['post_title'] );
		if ( $slug === '' ) {
			$slug = uniqid();
		}
		$postType = (string) ( $postData['post_type'] ?? 'post' );
		$parent   = (int) ( $postData['post_parent'] ?? 0 );
		$postData['post_name'] = $this->uniquePostSlug( $slug, $postType, $parent, 0 );

		$postId = ( new Posts() )->insert( $postData );
		if ( $postId <= 0 ) {
			throw new LogicException( 'Failed to insert post' );
		}

		$this->writeMeta( $postId, $data['meta'] ?? null );
		$this->writeTerms( $postId, $data );

		return $postId;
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
		$posts = new Posts();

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

			$metas = new PostMeta();
			foreach ( $metas->select( array( 'post_id' => $postId ), array( 'meta_key' ) ) as $row ) {
				$metas->deleteValue( $postId, (string) $row['meta_key'] );
			}

			return $postId;
		}

		$postData = $this->normalizePostData(
			array(
				'post_title'  => 'Auto-draft',
				'post_type'   => $postType,
				'post_author' => $userId,
				'post_status' => 'auto-draft',
			),
			true
		);
		$postData['post_name'] = $this->uniquePostSlug( uniqid(), $postType, 0, 0 );

		$postId = $posts->insert( $postData );
		if ( $postId <= 0 ) {
			throw new LogicException( 'Failed to insert post' );
		}

		return $postId;
	}

	/**
	 * 更新文章核心列；meta 与 term 只在传入对应键时改写。
	 *
	 * @param int                  $postId   文章 ID
	 * @param array<string, mixed> $data     待更新字段
	 * @param array<string, mixed> $existing 调用方已读出的文章行（如动作层为权限判断读过）；
	 *                                       缺省时由本方法自查，避免同一请求重复查询
	 * @return int posts 表受影响行数
	 */
	public function update( int $postId, array $data, ?array $existing = null ): int {
		$posts    = new Posts();
		$existing ??= $posts->get( $postId );
		if ( $existing === null ) {
			throw new LogicException( 'Post not found' );
		}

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
				$postData['post_name'] = $this->uniquePostSlug( $slug, $postType, $parent, $postId );
			}
		}

		$affected = $postData === array() ? 0 : $posts->update( $postData, array( 'ID' => $postId ) );

		if ( array_key_exists( 'meta', $data ) ) {
			$this->writeMeta( $postId, $data['meta'] );
		}
		if ( array_key_exists( 'term_taxonomy_ids', $data ) || array_key_exists( 'terms', $data ) ) {
			$this->writeTerms( $postId, $data );
		}

		return $affected;
	}

	/**
	 * 删除文章并清理其 meta 与 term 关联。
	 *
	 * @param int $postId 文章 ID
	 * @return int 删除的文章行数
	 */
	public function delete( int $postId ): int {
		$posts = new Posts();
		if ( $posts->get( $postId ) === null ) {
			throw new LogicException( 'Post not found' );
		}

		$termTaxonomyIds = $this->termTaxonomyIds( $postId );
		( new PostMeta() )->delete( array( 'post_id' => $postId ) );
		( new TermRelationships() )->deleteByObject( $postId );
		$this->refreshTermCounts( $termTaxonomyIds );

		return $posts->delete( array( 'ID' => $postId ) );
	}

	/**
	 * 把已发布内容的编辑保存为待审 revision：同原文只保留一条，重复编辑覆盖最新那条。
	 *
	 * 对齐 wnd 的 Wnd_Insert_Post::should_be_update_reversion：普通用户改已发布内容落 pending 时，
	 * 正文不直接覆盖原文，而是写进 post_type=revision、post_parent=原文 的副本，等审核通过再恢复。
	 * 副本的作者沿用原文，保证对象级 edit_post 判断与原文一致。
	 *
	 * @param int                  $sourcePostId 原文 ID
	 * @param array<string, mixed> $data         待写入的正文与 meta / term
	 * @param array<string, mixed> $existing     调用方已读出的原文行，避免重复查询
	 * @return int revision ID
	 */
	public function saveRevision( int $sourcePostId, array $data, ?array $existing = null ): int {
		$source = $existing ?? ( new Posts() )->get( $sourcePostId );
		if ( $source === null ) {
			throw new LogicException( 'Post not found' );
		}

		$revisionData = array(
			'post_author'  => (int) $source['post_author'],
			'post_title'   => $data['post_title'] ?? $source['post_title'],
			'post_content' => $data['post_content'] ?? $source['post_content'],
			'post_excerpt' => $data['post_excerpt'] ?? $source['post_excerpt'],
			'post_status'  => 'pending',
			'post_parent'  => $sourcePostId,
			'post_type'    => 'revision',
			'post_name'    => uniqid(),
		);

		// 只有调用方确实带了分区才透传，避免 null 被 update() 当成清空指令。
		if ( array_key_exists( 'meta', $data ) ) {
			$revisionData['meta'] = $data['meta'];
		}
		if ( array_key_exists( 'terms', $data ) ) {
			$revisionData['terms'] = $data['terms'];
		}

		$revisionId = $this->latestRevisionId( $sourcePostId );
		if ( $revisionId > 0 ) {
			$this->update( $revisionId, $revisionData );

			return $revisionId;
		}

		return $this->create( $revisionData );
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
		$revision = ( new Posts() )->get( $revisionId );
		if ( $revision === null || (string) $revision['post_type'] !== 'revision' ) {
			throw new LogicException( 'Revision not found' );
		}

		$sourcePostId = (int) $revision['post_parent'];
		$source       = ( new Posts() )->get( $sourcePostId );
		if ( $source === null ) {
			throw new LogicException( 'Post not found' );
		}

		$data = array(
			'post_title'        => $revision['post_title'],
			'post_content'      => $revision['post_content'],
			'post_excerpt'      => $revision['post_excerpt'],
			'post_status'       => $status,
			'meta'              => $this->revisionMeta( $revisionId ),
			'term_taxonomy_ids' => $this->termTaxonomyIds( $revisionId ),
		);
		$this->update( $sourcePostId, $data, $source );
		$this->delete( $revisionId );

		return $sourcePostId;
	}

	/**
	 * 取原文最新一条 pending revision，没有返回 0。
	 * @param int $sourcePostId 原文 ID
	 * @return int revision ID，无副本为 0
	 */
	private function latestRevisionId( int $sourcePostId ): int {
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
	private function revisionMeta( int $revisionId ): array {
		$rows = ( new PostMeta() )->select( array( 'post_id' => $revisionId ), array( 'meta_key', 'meta_value' ) );

		$meta = array();
		foreach ( $rows as $row ) {
			$key = (string) $row['meta_key'];
			$meta[ $key ] = maybe_unserialize( $row['meta_value'] );
		}

		return $meta;
	}

	/**
	 * 按白名单清洗 post 核心列，新建时补默认状态与类型。
	 *
	 * @param array<string, mixed> $data    原始输入
	 * @param bool                 $isCreate 是否为新建
	 * @return array<string, mixed> 可写入 posts 表的字段
	 */
	private function normalizePostData( array $data, bool $isCreate ): array {
		$result = array();
		foreach ( self::POST_COLUMNS as $column ) {
			if ( ! array_key_exists( $column, $data ) ) {
				continue;
			}
			$result[ $column ] = in_array( $column, self::INTEGER_COLUMNS, true )
				? $this->normalizeInteger( $data[ $column ] )
				: $this->normalizeText( $data[ $column ] );
		}

		if ( $isCreate ) {
			if ( ! array_key_exists( 'post_status', $result ) ) {
				$result['post_status'] = 'pending';
			}
			if ( ! array_key_exists( 'post_type', $result ) ) {
				$result['post_type'] = 'post';
			}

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
	 * @param int   $postId 文章 ID
	 * @param mixed $meta   键到值的映射
	 * @return void 无返回值
	 */
	private function writeMeta( int $postId, mixed $meta ): void {
		if ( ! is_array( $meta ) ) {
			return;
		}

		$table = new PostMeta();
		foreach ( $meta as $key => $value ) {
			if ( is_string( $key ) && $key !== '' ) {
				$table->setValue( $postId, $key, $value );
			}
		}
	}

	/**
	 * 写入文章分类关联：接受 term_taxonomy_id 列表或按分类法分组的列表。
	 * 分组值允许混用已有 ID 与分类项名称：ID 按归属过滤，名称经 TermService 复用或新建。
	 *
	 * @param int                  $postId 文章 ID
	 * @param array<string, mixed> $data   原始输入
	 * @return void 无返回值
	 */
	private function writeTerms( int $postId, array $data ): void {
		$termTaxonomyIds = $this->normalizeIdList( $data['term_taxonomy_ids'] ?? null );
		$terms           = $data['terms'] ?? null;

		if ( is_array( $terms ) ) {
			foreach ( $terms as $taxonomy => $values ) {
				$taxonomyName    = (string) $taxonomy;
				$candidates      = $this->normalizeIdList( $values );
				$termTaxonomyIds = array_merge( $termTaxonomyIds, $this->filterIdsByTaxonomy( $candidates, $taxonomyName ) );
				$termTaxonomyIds = array_merge( $termTaxonomyIds, $this->resolveTermNames( $values, $taxonomyName ) );
			}
		}

		// 关联集合未变化时跳过整段替换，避免无意义的 DELETE / INSERT 与 count 刷新。
		$oldIds = $this->termTaxonomyIds( $postId );
		$newIds = array_values( array_unique( $termTaxonomyIds ) );

		$oldSorted = $oldIds;
		sort( $oldSorted );
		$newSorted = $newIds;
		sort( $newSorted );

		if ( $oldSorted === $newSorted ) {
			return;
		}

		( new TermRelationships() )->replaceTerms( $postId, $newIds );
		$this->refreshTermCounts( array_merge( $oldIds, $newIds ) );
	}

	/**
	 * 把分类项名称解析为 term_taxonomy_id：数字按 ID 跳过，字符串交由 TermService 复用或新建。
	 *
	 * @param mixed  $values    分类法下的值列表
	 * @param string $taxonomy  分类法名
	 * @return array<int, int> 解析出的关联行 ID
	 */
	private function resolveTermNames( mixed $values, string $taxonomy ): array {
		if ( ! is_array( $values ) || $taxonomy === '' ) {
			return array();
		}

		$termService = new TermService();
		$ids         = array();
		foreach ( $values as $value ) {
			if ( is_string( $value ) && trim( $value ) !== '' ) {
				$ids[] = $termService->resolveOrCreate( array( 'taxonomy' => $taxonomy, 'name' => $value ) );
			}
		}

		return $ids;
	}

	/**
	 * 按分类法过滤 term_taxonomy_id，只保留归属于指定 taxonomy 的 ID。
	 *
	 * @param array<int, int> $ids      term_taxonomy_id 列表
	 * @param string          $taxonomy 分类法名
	 * @return array<int, int> 归属匹配的 ID 列表
	 */
	private function filterIdsByTaxonomy( array $ids, string $taxonomy ): array {
		if ( $ids === array() ) {
			return array();
		}
		if ( $taxonomy === '' ) {
			return array();
		}

		$rows = ( new TermTaxonomy() )->queryByFieldIds(
			'term_taxonomy_id',
			$ids,
			array( 'columns' => array( 'term_taxonomy_id', 'taxonomy' ) )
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
	 * 按同一类型与父级生成未被占用的 slug，冲突时追加递增后缀。
	 *
	 * @param string $slug      清洗后的 slug
	 * @param string $postType  内容类型
	 * @param int    $parent    父文章 ID
	 * @param int    $excludeId 排除的文章 ID，新建时为 0
	 * @return string 唯一化后的 slug
	 */
	private function uniquePostSlug( string $slug, string $postType, int $parent, int $excludeId ): string {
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
	private function termTaxonomyIds( int $postId ): array {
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
