<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\Posts;
use App\Service\AbstractService;
use App\Service\PostAttachmentMigrator;
use App\Service\PostDateResolver;
use App\Service\PostDeleteCleanup;
use App\Service\PostPartitionWriter;
use App\Service\PostSlugGenerator;
use App\Service\PostWriteData;
use App\Service\ServiceException;
use Closure;
use InvalidArgumentException;
use Medoo\Medoo;
use RuntimeException;
use function __;

/**
 * 文章写入服务：编排主表、独立 meta、wnd_meta 与 term 关联的事务写入，以及草稿、修订流程。
 *
 * 只接收 PostWriteData 值对象，不判权限、不做流程控制（status / 发布判定在动作层）、
 * 不组 HTTP 响应；实体不存在抛 ServiceException（预期业务裁决），写入失败抛 RuntimeException，
 * 必填字段缺失抛 InvalidArgumentException。
 * 字段清洗在值对象完成，日期口径由 PostDateResolver 负责，slug 唯一化由 PostSlugGenerator 负责，
 * meta / wnd_meta / term 分区读写由 PostPartitionWriter 负责；本类只做流程编排与并发守卫。
 */
final class PostService extends AbstractService {
	/**
	 * 乐观并发比对的快照列：作者、状态、类型是权限与待审裁决依据；
	 * 修改时间随每次核心列更新刷新，充当秒级版本号拦住跨秒的其它改动。
	 * 标题、正文、slug 等非权限列不入守卫，避免他人改标题让自己的局部更新误报冲突。
	 */
	private const SNAPSHOT_COLUMNS = array(
		'post_author',
		'post_status',
		'post_type',
		'post_modified',
		'post_modified_gmt',
	);

	/**
	 * 新建文章及其独立 meta、wnd_meta 与 term 关联。
	 *
	 * @param PostWriteData $data post 字段，meta / wnd_meta 与 term_ids / terms 为可选属性
	 * @return int 新文章 ID
	 */
	public function create( PostWriteData $data ): int {
		// 主表与全部附属分区在同一事务里写，附属数据失败时一并回滚主表。
		return $this->runInTransaction( function () use ( $data ): int {
			// 补默认值后校验必填项，标题为空直接拒绝。
			$postData = $this->normalizePostData( $data, true );
			if ( ( $postData['post_title'] ?? '' ) === '' ) {
				throw new InvalidArgumentException( 'post_title is required' );
			}

			// 提交名与标题都清洗为空时才退化为随机串，其余情况沿用标题语义。
			$slug = static::sanitizeSlug( (string) ( $postData['post_name'] ?? '' ) );
			if ( $slug === '' ) {
				$slug = static::sanitizeSlug( (string) $postData['post_title'] );
			}
			if ( $slug === '' ) {
				$slug = uniqid();
			}
			$postType = (string) ( $postData['post_type'] ?? 'post' );
			$postData['post_name'] = ( new PostSlugGenerator() )->buildUniqueSlug( $slug, $postType, 0 );

			// 主表落库失败即终止，避免留下没有正文的孤儿附属数据。
			$postId = ( new Posts() )->insert( $postData );
			if ( $postId <= 0 ) {
				throw new RuntimeException( 'Failed to insert post' );
			}

			// 主表成功后再写附属数据；meta / wnd_meta 按增量写入，term 分区按名称或 ID 解析。
			$partitions = new PostPartitionWriter();
			$partitions->writeMeta( $postId, $data->meta );
			$partitions->writeWndMeta( $postId, $data->wndMeta );
			$partitions->writeTerms( $postId, $data );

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

			// 策略一：复用当前用户最早的 auto-draft，只重置标题；同用户并发复用同一篇是预期行为。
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

			// 策略二：接管他人超过一天未编辑的草稿。按读到的旧归属做原子条件更新，
			// 归属由他人改为自己必然改动行，抢不到说明已被别人接管，直接走策略三新建。
			$cutoff = ( new PostDateResolver() )->staleDraftCutoff();
			$stale  = $posts->select(
				array(
					'post_status'      => 'auto-draft',
					'post_type'        => $postType,
					'post_modified[<]' => $cutoff,
					'ORDER'            => array( 'ID' => 'ASC' ),
					'LIMIT'            => 1,
				),
				array( 'ID', 'post_author' )
			);

			if ( $stale !== array() ) {
				$postId  = (int) $stale[0]['ID'];
				$claimed = $posts->update(
					array( 'post_title' => 'Auto-draft', 'post_author' => $userId ),
					array( 'ID' => $postId ),
					array( 'post_status' => 'auto-draft', 'post_author' => $stale[0]['post_author'] )
				);
				if ( $claimed > 0 ) {
					// 接管成功后清掉旧归属的 meta 与分类关联，并刷新受影响 term 计数。
					( new PostPartitionWriter() )->clearPartitions( $postId );

					return $postId;
				}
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
			$postData['post_name'] = ( new PostSlugGenerator() )->buildUniqueSlug( uniqid(), $postType, 0 );

			$postId = $posts->insert( $postData );
			if ( $postId <= 0 ) {
				throw new RuntimeException( 'Failed to insert post' );
			}

			return $postId;
		} );
	}

	/**
	 * 更新文章核心列；附属分区只在传入对应键时改写。
	 *
	 * @param int           $postId   文章 ID
	 * @param PostWriteData $data     待更新字段
	 * @param ?array        $existing 调用方已读出的文章行（如动作层为权限判断读过）；
	 *                                缺省时由本方法自查，避免同一请求重复查询
	 * @return int posts 表受影响行数
	 */
	public function update( int $postId, PostWriteData $data, ?array $existing = null ): int {
		// 主表与全部附属分区在同一事务里写，附属数据失败时一并回滚主表。
		return $this->runInTransaction( function () use ( $postId, $data, $existing ): int {
			// 原文可由调用方带入复用，缺省时自查，避免同一请求重复查询。
			$posts    = new Posts();
			$existing ??= $posts->get( $postId );
			if ( $existing === null ) {
				throw new ServiceException( 'post_not_found', __( 'Post not found', 'wkr' ) );
			}

			// 空 slug 不覆盖已有值，避免 post_name 形态的内容失去详情链接。
			$postData = $this->normalizePostData( $data, false );
			if ( array_key_exists( 'post_name', $postData ) ) {
				$slug = static::sanitizeSlug( (string) $postData['post_name'] );
				if ( $slug === '' ) {
					unset( $postData['post_name'] );
				} else {
					$postType = (string) ( $postData['post_type'] ?? $existing['post_type'] );
					$postData['post_name'] = ( new PostSlugGenerator() )->buildUniqueSlug( $slug, $postType, $postId );
				}
			}

			// 有核心列更新时补修改时间与发布日期，放在清洗之后以免空 slug 单独触发主表写入。
			if ( $postData !== array() ) {
				$dates = new PostDateResolver();
				$now   = $dates->currentTimes();

				// 自动草稿、草稿、待审转为定稿/发布态时，发布日期取当前时刻而非入库时间；
				// 已定稿内容再编辑或改状态保留原发布日期，请求显式给日期则尊重请求值。
				if ( $dates->shouldRefreshPostDate( $existing, $postData ) ) {
					$postData['post_date']     = $now['local'];
					$postData['post_date_gmt'] = $now['gmt'];
				}
				if ( ! array_key_exists( 'post_modified', $postData ) ) {
					$postData['post_modified'] = $now['local'];
				}
				if ( ! array_key_exists( 'post_modified_gmt', $postData ) ) {
					$postData['post_modified_gmt'] = $now['gmt'];
				}
			}

			// 核心列落库带上读取时的快照列做守卫，避免 checkAccess 与 execute 之间
			// 作者、状态或类型被他人改动后仍按旧权限覆盖；守卫不并入身份条件，保留行级精确缓存失效。
			$guard = array();
			foreach ( static::SNAPSHOT_COLUMNS as $column ) {
				if ( array_key_exists( $column, $existing ) ) {
					$guard[ $column ] = $existing[ $column ];
				}
			}
			$affected = $postData === array() ? 0 : $posts->update( $postData, array( 'ID' => $postId ), $guard );

			// MySQL 值未变化时受影响行数为 0，需复核当前行是否仍等于快照，避免误报冲突。
			if ( $affected === 0 && $postData !== array() ) {
				$current = $posts->get( $postId );
				if ( $current === null || static::snapshotChanged( $current, $existing ) ) {
					throw new ServiceException( 'post_changed', __( 'Post has been changed by another request', 'wkr' ), 409 );
				}
			}

			// 附属数据按分区独立处理，null 表示本次不动。
			$partitions = new PostPartitionWriter();
			if ( $data->meta !== null ) {
				$partitions->writeMeta( $postId, $data->meta );
			}
			if ( $data->wndMeta !== null ) {
				$partitions->writeWndMeta( $postId, $data->wndMeta );
			}
			if ( $data->termIds !== null || $data->terms !== null ) {
				$partitions->writeTerms( $postId, $data );
			}

			return $affected;
		} );
	}

	/**
	 * 删除文章并清理其全部归属数据：子 revision、附件、统计、评论、meta 与 term 关联。
	 *
	 * @param int $postId 文章 ID
	 * @return int 删除的文章行数
	 */
	public function delete( int $postId ): int {
		// 主表与全部关联清理在同一事务里，中途失败不留已删主表、残留关联的半成品。
		return $this->runInTransaction( function () use ( $postId ): int {
			$post = ( new Posts() )->get( $postId );
			if ( $post === null ) {
				throw new ServiceException( 'post_not_found', __( 'Post not found', 'wkr' ) );
			}

			return ( new PostDeleteCleanup() )->cleanup( $postId, $post );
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
	 * @param PostWriteData $data         待写入的正文与附属分区
	 * @param ?array        $existing     调用方已读出的原文行，避免重复查询
	 * @return int revision ID
	 */
	public function saveRevision( int $sourcePostId, PostWriteData $data, ?array $existing = null ): int {
		// 查副本与写入在同一事务里，避免查到副本后写入失败留下半更新状态。
		return $this->runInTransaction( function () use ( $sourcePostId, $data, $existing ): int {
			// 先对原文行写原值以获取 InnoDB 行锁，直到事务提交才释放，使并发派生副本串行执行；
			// 放在读取之前，让 REPEATABLE READ 下后续一致性读能看到前一事务提交的副本。
			// 无数据变化，直接走 Medoo 而不经 Row：既不需要缓存失效，也不应发文章 update 钩子。
			$medoo = $GLOBALS['wpdb']->medoo();
			$medoo->update(
				'posts',
				array( 'post_modified' => Medoo::raw( '<post_modified>' ) ),
				array( 'ID' => $sourcePostId )
			);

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
			if ( $data->wndMeta !== null ) {
				$revisionFields['wnd_meta'] = $data->wndMeta;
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
	 * 审核通过：把 revision 的正文、meta、分类整组恢复到原文，再删除 revision。
	 *
	 * 正文、meta 与分类均以副本为准：分类按 term_taxonomy_id 整组替换，meta
	 * 先清掉原文上副本没有的键再写入副本的值（含 wnd_meta 等内部键）；副本名下
	 * 附件在删除副本前迁到原文、原文被顶替的旧封面一并清理，删除副本时其 meta
	 * 与关联由 delete 一并清理。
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

			// 正文与分类整组取自副本，状态由调用方指定。
			$partitions = new PostPartitionWriter();
			$data       = PostWriteData::createFromFields(
				array(
					'post_title'   => $revision['post_title'],
					'post_content' => $revision['post_content'],
					'post_excerpt' => $revision['post_excerpt'],
					'post_status'  => $status,
					'term_ids'     => $partitions->getTermTaxonomyIds( $revisionId ),
				)
			);
			// meta 走整组替换而非 update() 的增量写入，与分类恢复语义对齐。
			$revisionMeta = $partitions->getMeta( $revisionId );
			// 先对齐附件归属再整组替换 meta：删旧封面会清原文 wnd_meta 子键，
			// 且副本附件须在删除副本前迁走，避免连带删掉副本期间新上传的文件。
			PostAttachmentMigrator::migrate( $sourcePostId, $revisionId, $revisionMeta );
			$this->update( $sourcePostId, $data, $source );
			$partitions->replaceMeta( $sourcePostId, $revisionMeta );
			// 恢复原文后删除副本，其 meta 与关联由 delete 一并清理。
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
	 * 判断当前行与条件更新所依据的旧行在快照列上是否发生变化。
	 *
	 * @param array<string, mixed> $current  当前文章行
	 * @param array<string, mixed> $snapshot 条件更新依据的旧行
	 * @return bool 有变化返回 true
	 */
	private static function snapshotChanged( array $current, array $snapshot ): bool {
		foreach ( static::SNAPSHOT_COLUMNS as $column ) {
			if ( ! array_key_exists( $column, $snapshot ) ) {
				continue;
			}
			if ( (string) ( $current[ $column ] ?? '' ) !== (string) ( $snapshot[ $column ] ?? '' ) ) {
				return true;
			}
		}

		return false;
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
		$result = ( new PostDateResolver() )->normalizeDates( $result, $isCreate );

		// 清洗已在值对象完成，这里只补新建时才需要的状态与类型默认值。
		if ( $isCreate ) {
			if ( ! array_key_exists( 'post_status', $result ) ) {
				$result['post_status'] = 'pending';
			}
			if ( ! array_key_exists( 'post_type', $result ) ) {
				$result['post_type'] = 'post';
			}
		}

		return $result;
	}
}
