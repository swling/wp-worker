<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\PostMeta;
use App\DB\Table\TermRelationships;
use App\DB\Table\TermTaxonomy;
use App\DB\Table\WndAttachments;
use App\Service\AbstractService;
use App\Service\PostWriteData;
use App\Service\TermService;
use function delete_post_meta;
use function maybe_unserialize;
use function update_post_meta;
use function wkr_delete_post_meta;
use function wkr_update_post_meta;

/**
 * 文章附属分区读写：独立 meta 与 wnd_meta 子键的写入及整组替换、term 关联替换与 term 计数刷新。
 * 由 PostService 在事务内调用，不自行开启事务。
 */
final class PostPartitionWriter extends AbstractService {
	/**
	 * 写入独立 meta 行：增量写入本次提供的键，值为 null 删除该键；
	 * 分区为 null 或空数组不改，跳过空键、wnd_meta 容器键与已登记的附件归属键。
	 *
	 * @param int                  $postId 目标文章 ID，用于定位 meta 归属行
	 * @param ?array<string, mixed> $meta   提交的独立键到值映射，null 表示未提交 meta 分区而跳过写入
	 * @return void 直接写库，供调用方在事务内完成附属数据落库
	 */
	public function writeMeta( int $postId, ?array $meta ): void {
		if ( $meta === null || $meta === array() ) {
			return;
		}

		$attachmentKeys = $this->getAttachmentKeys( $postId );
		foreach ( $meta as $key => $value ) {
			if ( ! is_string( $key ) || PostWriteData::isProtectedMetaKey( $key ) ) {
				continue;
			}
			if ( in_array( $key, $attachmentKeys, true ) ) {
				continue;
			}
			if ( $value === null ) {
				delete_post_meta( $postId, $key );
				continue;
			}
			update_post_meta( $postId, $key, $value );
		}
	}

	/**
	 * 增量合并 wnd_meta 数组的扁平业务子键，保留未提交的其他子键；
	 * 子键值为 null 表示删除该子键，分区为 null 或空数组不改。
	 *
	 * 只接受扁平子键字典，不接收整个 wnd_meta 容器。附件归属子键按附件表实际登记的
	 * post_id + meta_key 保护：上传接口的 meta_key 允许任意非空串，凡已登记的键都不可经
	 * 公开写接口改动或删除，避免覆盖封面或让原文留下指向已删附件的悬空引用。
	 *
	 * @param int                  $postId  目标文章 ID，用于定位附件归属与 wnd_meta 行
	 * @param ?array<string, mixed> $wndMeta 提交的扁平子键到值映射，null 表示未提交 wnd_meta 分区
	 * @return void 直接写库，供调用方在事务内完成附属数据落库
	 */
	public function writeWndMeta( int $postId, ?array $wndMeta ): void {
		if ( $wndMeta === null || $wndMeta === array() ) {
			return;
		}

		$attachmentKeys = $this->getAttachmentKeys( $postId );
		foreach ( $wndMeta as $subKey => $subValue ) {
			if ( ! is_string( $subKey ) || $subKey === '' ) {
				continue;
			}
			if ( in_array( $subKey, $attachmentKeys, true ) ) {
				continue;
			}
			if ( $subValue === null ) {
				wkr_delete_post_meta( $postId, $subKey );
				continue;
			}
			wkr_update_post_meta( $postId, $subKey, $subValue );
		}
	}

	/**
	 * 取文章已登记的附件归属键：上传接口允许指定任意非空 meta_key，
	 * 两个 meta 分区据此保护归属键，不硬编码键名也不按下划线前缀猜测。
	 *
	 * @param int $postId 文章 ID，用于按 post_id 读取附件归属键
	 * @return array<int, string> 非空的归属键列表
	 */
	private function getAttachmentKeys( int $postId ): array {
		$keys = array();
		$rows = ( new WndAttachments() )->select( array( 'post_id' => $postId ), array( 'meta_key' ) );
		foreach ( $rows as $row ) {
			$key = (string) ( $row['meta_key'] ?? '' );
			if ( $key !== '' ) {
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * 按副本快照整组替换文章 meta：清掉原文上副本没有的键，再写入副本的值。
	 * 公开写接口的内部键保护在 writeMeta() 层，审核恢复走本方法不做该过滤。
	 *
	 * @param int                  $postId 原文 ID，先据此读出原有键再按快照决定增删
	 * @param array<string, mixed> $meta   副本的完整 meta 快照，用于确定保留、覆盖与删除哪些键
	 * @return void 直接写库，供审核恢复把原文 meta 与副本对齐
	 */
	public function replaceMeta( int $postId, array $meta ): void {
		foreach ( array_keys( $this->getMeta( $postId ) ) as $key ) {
			$name = (string) $key;
			if ( ! array_key_exists( $name, $meta ) ) {
				delete_post_meta( $postId, $name );
			}
		}

		foreach ( $meta as $key => $value ) {
			if ( is_string( $key ) && $key !== '' ) {
				update_post_meta( $postId, $key, $value );
			}
		}
	}

	/**
	 * 读取文章全部 meta 并反序列化，供审核恢复取副本快照。
	 *
	 * @param int $postId 文章或副本 ID，用于按 post_id 读取 meta 行
	 * @return array<string, mixed> 反序列化后的键值映射，供审核恢复整组替换原文 meta
	 */
	public function getMeta( int $postId ): array {
		$rows = ( new PostMeta() )->row->select( array( 'post_id' => $postId ), array( 'meta_key', 'meta_value' ) );

		$meta = array();
		foreach ( $rows as $row ) {
			$key = (string) $row['meta_key'];
			$meta[ $key ] = maybe_unserialize( $row['meta_value'] );
		}

		return $meta;
	}

	/**
	 * 清空文章全部 meta，供接管他人过期草稿时丢弃旧归属数据。
	 *
	 * @param int $postId 被接管草稿 ID，用于按 post_id 批量删除旧归属数据
	 * @return void 直接写库，供调用方完成草稿接管
	 */
	public function clearMeta( int $postId ): void {
		( new PostMeta() )->delete( array( 'post_id' => $postId ) );
	}

	/**
	 * 清空文章的全部附属分区：先记下关联 ID，再清 meta 与关联，最后刷新受影响 term 计数。
	 *
	 * @param int $postId 待删除文章 ID，用于先取关联 ID 再清附属数据并刷新计数
	 * @return void 直接写库，供调用方在删除文章事务中一并清理附属数据
	 */
	public function clearPartitions( int $postId ): void {
		$termTaxonomyIds = $this->getTermTaxonomyIds( $postId );
		$this->clearMeta( $postId );
		( new TermRelationships() )->deleteByObject( $postId );
		$this->refreshTermCounts( $termTaxonomyIds );
	}

	/**
	 * 写入文章分类关联：接受已解析的关联 ID 列表，或按分类法分组的值列表。
	 * 分组值按 hierarchical 分流：层级分类法的值当 ID 按归属过滤，非层级的值当 slug 或名称复用或新建。
	 *
	 * @param int           $postId 目标文章 ID，用于读取旧关联并整组替换
	 * @param PostWriteData $data   写入值对象，取 term_ids 与 terms 分区解析目标关联集合
	 * @return void 直接写库，供调用方在事务内完成分类关联落库
	 */
	public function writeTerms( int $postId, PostWriteData $data ): void {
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
	 * 取文章当前的分类关联 ID。
	 *
	 * @param int $postId 文章或副本 ID，用于读取其当前分类关联
	 * @return array<int, int> 关联 ID 列表，供恢复或替换时确定原关联集合
	 */
	public function getTermTaxonomyIds( int $postId ): array {
		$rows = ( new TermRelationships() )->select( array( 'object_id' => $postId ), array( 'term_taxonomy_id' ) );

		return array_map( static fn ( array $row ): int => (int) $row['term_taxonomy_id'], $rows );
	}

	/**
	 * 按实际关联行数刷新 term_taxonomy.count，覆盖新增与移除的两侧。
	 *
	 * @param array<int, int> $termTaxonomyIds 新增与移除两侧的关联 ID，用于按实际行数重算 count
	 * @return void 直接写库，供调用方保持分类项计数与实际关联一致
	 */
	public function refreshTermCounts( array $termTaxonomyIds ): void {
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
