<?php
declare( strict_types=1 );

namespace App\Service;

use App\DB\Table\PostMeta;
use App\DB\Table\Posts;
use App\DB\Table\TermRelationships;
use App\DB\Table\TermTaxonomy;
use App\Service\ServiceException;
use App\SiteOptions;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Medoo\Medoo;
use RuntimeException;
use function __;
use function delete_post_meta;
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
	 * 未发布态：这些状态的 post_date 只是入库时间，转为定稿/发布态时才刷新为当前时刻。
	 * private / wnd-closed 等已定稿态不在此列，避免来回改状态反复重置发布日期。
	 */
	private const UNPUBLISHED_STATUSES = array( 'auto-draft', 'draft', 'pending' );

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

			// 提交名与标题都清洗为空时才退化为随机串，其余情况沿用标题语义。
			$slug = $this->sanitizeSlug( (string) ( $postData['post_name'] ?? '' ) );
			if ( $slug === '' ) {
				$slug = $this->sanitizeSlug( (string) $postData['post_title'] );
			}
			if ( $slug === '' ) {
				$slug = uniqid();
			}
			$postType = (string) ( $postData['post_type'] ?? 'post' );
			$postData['post_name'] = $this->buildUniquePostSlug( $slug, $postType, 0 );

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
			$cutoff = static::siteNow()->modify( '-1 day' )->format( 'Y-m-d H:i:s' );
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
					// 接管成功后清掉它的全部 meta，一次按 post_id 批量删除。
					( new PostMeta() )->delete( array( 'post_id' => $postId ) );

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
			$postData['post_name'] = $this->buildUniquePostSlug( uniqid(), $postType, 0 );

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

			// 空 slug 不覆盖已有值，避免 post_name 形态的内容失去详情链接。
			$postData = $this->normalizePostData( $data, false );
			if ( array_key_exists( 'post_name', $postData ) ) {
				$slug = $this->sanitizeSlug( (string) $postData['post_name'] );
				if ( $slug === '' ) {
					unset( $postData['post_name'] );
				} else {
					$postType = (string) ( $postData['post_type'] ?? $existing['post_type'] );
					$postData['post_name'] = $this->buildUniquePostSlug( $slug, $postType, $postId );
				}
			}

			// 有核心列更新时补修改时间与发布日期，放在清洗之后以免空 slug 单独触发主表写入。
			if ( $postData !== array() ) {
				$now = static::currentPostTimes();

				// 自动草稿、草稿、待审转为定稿/发布态时，发布日期取当前时刻而非入库时间；
				// 已定稿内容再编辑或改状态保留原发布日期，请求显式给日期则尊重请求值。
				if ( static::shouldRefreshPostDate( $existing, $postData ) ) {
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
	 * 先清掉原文上副本没有的键再写入副本的值（含 wnd_meta 等内部键，供恢复
	 * 编辑副本期间新上传的附件归属），删除副本时其 meta 与关联由 delete 一并清理。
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
			$data = PostWriteData::createFromFields(
				array(
					'post_title'   => $revision['post_title'],
					'post_content' => $revision['post_content'],
					'post_excerpt' => $revision['post_excerpt'],
					'post_status'  => $status,
					'term_ids'     => $this->getTermTaxonomyIds( $revisionId ),
				)
			);
			// meta 走整组替换而非 update() 的增量写入，与分类恢复语义对齐。
			$revisionMeta = $this->loadPostMeta( $revisionId );
			$this->update( $sourcePostId, $data, $source );
			$this->replacePostMeta( $sourcePostId, $revisionMeta );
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
	 * 读取文章全部 meta。
	 * @param int $postId 文章 ID
	 * @return array<string, mixed> meta 键到值的映射
	 */
	private function loadPostMeta( int $postId ): array {
		$rows = ( new PostMeta() )->row->select( array( 'post_id' => $postId ), array( 'meta_key', 'meta_value' ) );

		$meta = array();
		foreach ( $rows as $row ) {
			$key = (string) $row['meta_key'];
			$meta[ $key ] = maybe_unserialize( $row['meta_value'] );
		}

		return $meta;
	}

	/**
	 * 按副本快照整组替换文章 meta：清掉原文上副本没有的键，再写入副本的值。
	 * 公开写接口的内部键保护在 writeMeta() 层，审核恢复走内部路径不做该过滤。
	 *
	 * @param int                  $postId 文章 ID
	 * @param array<string, mixed> $meta   副本的 meta 快照
	 * @return void 无返回值
	 */
	private function replacePostMeta( int $postId, array $meta ): void {
		foreach ( array_keys( $this->loadPostMeta( $postId ) ) as $key ) {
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
	 * 判断文章是否由未发布态转为定稿/发布态，且请求未指定发布日期。
	 *
	 * @param array<string, mixed> $existing 已读出的原文行，取原状态判断是否曾发布
	 * @param array<string, mixed> $postData 本次待写入的核心列，取目标状态与是否显式给日期
	 * @return bool true 表示需要用当前时刻覆盖入库时写下的发布日期
	 */
	private static function shouldRefreshPostDate( array $existing, array $postData ): bool {
		if ( ! array_key_exists( 'post_status', $postData ) ) {
			return false;
		}
		if ( array_key_exists( 'post_date', $postData ) || array_key_exists( 'post_date_gmt', $postData ) ) {
			return false;
		}
		if ( ! in_array( (string) ( $existing['post_status'] ?? '' ), static::UNPUBLISHED_STATUSES, true ) ) {
			return false;
		}

		return ! in_array( (string) $postData['post_status'], static::UNPUBLISHED_STATUSES, true );
	}

	/**
	 * 本地时间与 GMT 成对补齐：只提交一侧时按站点时区换算另一侧。
	 *
	 * @param array<string, string|int> $result 待写入的核心列，按引用回填缺失的配对日期
	 * @return void 直接修改 $result，供调用方继续补默认值并落库
	 */
	private static function pairDates( array &$result ): void {
		$siteZone = SiteOptions::getTimezoneString();
		$pairs    = array(
			array( 'post_date', 'post_date_gmt' ),
			array( 'post_modified', 'post_modified_gmt' ),
		);

		foreach ( $pairs as $pair ) {
			if ( isset( $result[ $pair[0] ], $result[ $pair[1] ] ) ) {
				continue;
			}
			if ( isset( $result[ $pair[0] ] ) ) {
				$result[ $pair[1] ] = static::convertDateZone( (string) $result[ $pair[0] ], $siteZone, 'UTC' );
			} elseif ( isset( $result[ $pair[1] ] ) ) {
				$result[ $pair[0] ] = static::convertDateZone( (string) $result[ $pair[1] ], 'UTC', $siteZone );
			}
		}
	}

	/**
	 * 取站点当前时刻：按 WordPress 时区选项构造，供本地时间列与过期判断共用。
	 * @return DateTimeImmutable 带站点时区的当前时刻，供格式化与过期 cutoff 计算
	 */
	private static function siteNow(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( SiteOptions::getTimezoneString() ) );
	}

	/**
	 * 取当前本地与 GMT 时间：同一时刻分别按站点时区与 UTC 格式化。
	 * @return array{local: string, gmt: string} 成对写入 posts 日期列的本地时间与 GMT 时间
	 */
	private static function currentPostTimes(): array {
		$now = static::siteNow();
		$utc = $now->setTimezone( new DateTimeZone( 'UTC' ) );

		return array(
			'local' => $now->format( 'Y-m-d H:i:s' ),
			'gmt'   => $utc->format( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * 在指定时区之间换算 Y-m-d H:i:s 时间串，使本地列与 GMT 列始终指向同一时刻。
	 *
	 * @param string $value    源日期字符串，为已通过格式校验的一侧日期列
	 * @param string $fromZone 源日期列所属时区，用于解析 $value
	 * @param string $toZone   目标日期列所属时区，用于输出配对列
	 * @return string 可直接写入另一侧日期列的 Y-m-d H:i:s 时间
	 */
	private static function convertDateZone( string $value, string $fromZone, string $toZone ): string {
		$source = new DateTimeImmutable( $value, new DateTimeZone( $fromZone ) );
		$target = $source->setTimezone( new DateTimeZone( $toZone ) );

		return $target->format( 'Y-m-d H:i:s' );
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

		// 先按已提交的一侧换算另一侧，再补新建默认值，避免配对被 now/gmt 抢先占位。
		static::pairDates( $result );

		// 清洗已在值对象完成，这里只补新建时才需要的默认值。
		if ( $isCreate ) {
			// 状态与类型缺省为 pending / post。
			if ( ! array_key_exists( 'post_status', $result ) ) {
				$result['post_status'] = 'pending';
			}
			if ( ! array_key_exists( 'post_type', $result ) ) {
				$result['post_type'] = 'post';
			}

			// 四个时间列按站点时区统一取当前时刻，本地与 GMT 各一对。
			$times = static::currentPostTimes();
			$now   = $times['local'];
			$gmt   = $times['gmt'];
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
	 * 写入文章 meta：其值由 Meta 表类负责序列化，跳过内部受保护键。
	 * 编辑表单会原样回传读到的 wnd_meta 等内部行，这里忽略而非报错，
	 * 避免覆盖由附件与缩略图服务维护的数据。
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
			if ( is_string( $key ) && ! PostWriteData::isProtectedMetaKey( $key ) ) {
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
	 * 按内容类型生成未被占用的 slug，冲突时追加递增后缀，不因父级不同而放行重复 slug。
	 * 命名空间与详情路由的 post_type + post_name 查询、行缓存身份键保持一致。
	 *
	 * @param string $slug      清洗后的 slug
	 * @param string $postType  决定详情 URL 第一段与查询命名空间的内容类型
	 * @param int    $excludeId 排除的文章 ID，新建时为 0，用于更新时保留自身 slug
	 * @return string 唯一化后的 slug
	 */
	private function buildUniquePostSlug( string $slug, string $postType, int $excludeId ): string {
		if ( $slug === '' ) {
			return '';
		}

		$candidate = static::truncateSlug( $slug, 200 );
		$suffix    = 2;
		while ( $this->postSlugExists( $candidate, $postType, $excludeId ) ) {
			$candidate = static::truncateSlug( $slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
			++$suffix;
		}

		return $candidate;
	}

	/**
	 * 按字符截断 slug，避免追加后缀后超出 post_name 的 varchar(200) 列宽。
	 *
	 * @param string $slug      清洗后的合法 UTF-8 slug
	 * @param int    $maxLength 允许保留的字符数
	 * @return string 截断后的 slug，未超长时原样返回
	 */
	private static function truncateSlug( string $slug, int $maxLength ): string {
		if ( preg_match( '/^.{' . $maxLength . '}/us', $slug, $matches ) === 1 ) {
			return $matches[0];
		}

		return $slug;
	}

	/**
	 * 查询同内容类型下是否存在指定 slug；详情页路由只按类型与 slug 定位，不含父级。
	 *
	 * @param string $slug      待检查的 slug
	 * @param string $postType  限定查询命名空间的内容类型
	 * @param int    $excludeId 排除的文章 ID，0 表示不排除
	 * @return bool 已被占用返回 true
	 */
	private function postSlugExists( string $slug, string $postType, int $excludeId ): bool {
		$where = array(
			'post_name' => $slug,
			'post_type' => $postType,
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
