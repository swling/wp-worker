<?php
declare( strict_types=1 );

namespace App\Api\Action\Post;

use App\DB\Table\Posts;
use App\Http\HttpException;
use App\Http\Request;
use App\Permission\PostPermissionController;
use App\Schema\PostStatuses;
use App\Schema\PostTypes;
use App\Service\PostService;
use App\Service\PostWriteData;
use function __;
use function wkr_get_post_preview_url;

/**
 * POST /api/action/post/insert
 *
 * 新增或更新文章的统一写动作（对齐 Wnd_Insert_Post）：请求体带 post.ID 即更新，否则新建。
 * checkAccess 阶段经 PPC 裁决权限并装载原文；validate 只校验字段、算出写入状态与待审策略；
 * execute 只按结果转交 PostService 写入正文与 meta / wnd_meta / term 分区，不再判断权限。
 */
final class Insert extends ActionApiPost {
	/** 允许请求写入的 post 核心列；作者、密码、排序等管理列由服务端决定。 */
	private const WRITABLE_COLUMNS = array(
		'post_title',
		'post_name',
		'post_content',
		'post_excerpt',
		'post_status',
		'post_date',
		'post_date_gmt',
	);

	// 匿名投稿可直接触发写库，按 IP 限流防刷；部署可用 wkr_rate_limit_params 按类名调整。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;

	/** @var int 目标文章 ID，0 表示新建 */
	private int $id = 0;

	/** @var array<string, mixed> 已裁决的可写 post 字段 */
	private array $postData = array();

	/** @var ?array<string, mixed> meta 分区：独立 meta 行增量写入，分区 null / 空数组不改，键值 null 删该键 */
	private ?array $meta = null;

	/** @var ?array<string, mixed> wnd_meta 分区：扁平子键增量合并，分区 null / 空数组不改，子键 null 删该子键 */
	private ?array $wndMeta = null;

	/** @var ?array<string, mixed> term 分区：null 表示未提交、空数组表示清空 */
	private ?array $term = null;

	/** @var bool 更新时是否延迟生成修订版本 */
	private bool $deferRevision = false;

	/** @var array<int, mixed> 正文引用的附件 ID，预留供后期清理未使用附件，不参与写入 */
	private array $attachments = array();

	/**
	 * 权限在框架的权限阶段裁决：新建走部署写入门禁，更新先挡匿名再判对象级编辑权。
	 * 目标文章在这里装载一次并记为属性，validate / execute 复用同一份行。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，鉴权失败抛 401 / 403
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		$post = $this->parsePartitions( $request )['post'];
		$id   = $this->getPostId( $post );

		if ( $id <= 0 ) {
			$ppc = $this->getPermissionController( $this->getTextField( $post, 'post_type' ) );
			$ppc->guardCanInsert( $post, 0 );
			$ppc->checkCreate( $post );

			return;
		}

		// 匿名先挡在装载之前，避免按 ID 存在性区分 401 / 400。
		PostPermissionController::requireAuthenticated();
		$this->loadPost( $id );
		$ppc = $this->getPermissionController( (string) $this->post['post_type'] );
		$ppc->checkUpdate( $this->post );
		$ppc->guardCanInsert( $post, $id );
	}

	/**
	 * 解析文章分区并裁决写入字段，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段不合法抛 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$partitions = $this->parsePartitions( $request );
		$post       = $partitions['post'];
		$id         = $this->getPostId( $post );
		$type       = $id > 0 ? (string) $this->post['post_type'] : $this->getTextField( $post, 'post_type' );
		$ppc        = $this->getPermissionController( $type );

		// 请求提交的状态先按可写白名单校验：resolveStatus 会按角色降级或忽略请求值，
		// 不先拦住会让匿名或普通用户提交的内部态被静默吞掉，与 update-status 口径不一致。
		if ( array_key_exists( 'post_status', $post ) ) {
			$this->guardStatus( $this->getTextField( $post, 'post_status' ) );
		}

		$result = $id <= 0 ? $this->validateCreate( $post, $ppc ) : $this->validateUpdate( $post, $id, $ppc );
		// 裁决后复核：主题可通过 wkr_insert_post_status 或 PPC 子类改写终态，落库前仍须是可写状态。
		$this->guardStatus( (string) $result['post']['post_status'] );

		$this->id             = $id;
		$this->postData       = (array) $result['post'];
		$this->meta           = $partitions['meta'];
		$this->wndMeta        = $partitions['wnd_meta'];
		$this->term           = $partitions['term'];
		$this->attachments    = $partitions['attachments'];
		$this->deferRevision  = $id > 0 && $ppc->shouldDeferRevision( $this->post, $this->postData );

		// term 分区归属按原文内容类型裁决：revision 的分类在审核通过后恢复到原文。
		if ( is_array( $this->term ) && $this->term !== array() ) {
			$partitionType = $id > 0 ? $this->resolvePartitionPostType( $this->post ) : (string) $this->postData['post_type'];
			$this->guardTermTaxonomies( $partitionType );
		}

		// 更新 revision 自身时守卫 future：以请求原始状态为准，避免被下面的 pending 归一化掩盖。
		if ( $id > 0 ) {
			$ppc->guardRevisionFuture( $this->post, (string) ( $post['post_status'] ?? '' ) );
		}
	}

	/**
	 * 按属性中的分区写入文章。
	 * @return array<string, mixed> 文章 ID 与详情链接
	 */
	#[\Override]
	protected function execute(): array {
		$serviceData = $this->toServiceInput();
		$service     = new PostService();

		if ( $this->id <= 0 ) {
			return $this->buildPostResult( $service->create( $serviceData ) );
		}

		if ( $this->deferRevision ) {
			// 副本是待审态，用原文类型段 + 副本 ID 生成预览链接，供作者或管理员查看。
			$revisionId = $service->saveRevision( $this->id, $serviceData, $this->post );
			$revision   = ( new Posts() )->get( $revisionId );

			return array(
				'ID'       => $revisionId,
				'post_url' => $revision === null ? '' : wkr_get_post_preview_url( $revision, (string) $this->post['post_type'] ),
			);
		}

		$service->update( $this->id, $serviceData, $this->post );

		return $this->buildPostResult( $this->id );
	}

	/**
	 * 写成功后的响应：文章 ID 与详情链接，供前端提示"查看文章"。
	 * 读回写入后的行取链接，slug 由服务端生成或去重后可能与提交值不同；
	 * 非公开状态附 ?preview=true，作者或管理员点开即可预览。
	 *
	 * @param int $postId 文章 ID
	 * @return array<string, mixed> 含 ID 与 post_url 的响应数据
	 */
	private function buildPostResult( int $postId ): array {
		$post = ( new Posts() )->get( $postId );
		if ( $post === null ) {
			return array( 'ID' => $postId, 'post_url' => '' );
		}

		$segmentType = (string) $post['post_type'];
		if ( $segmentType === 'revision' ) {
			// 编辑副本的 URL 段取原文类型，标识仍用副本自身。
			$source      = ( new Posts() )->get( (int) $post['post_parent'] );
			$segmentType = $source === null ? '' : (string) $source['post_type'];
		}

		return array(
			'ID'       => $postId,
			'post_url' => wkr_get_post_preview_url( $post, $segmentType ),
		);
	}

	/**
	 * 取正文引用的附件 ID：预留给后期清理未使用附件的逻辑，本动作不据此写库。
	 *
	 * @return array<int, mixed> 附件 ID 列表
	 */
	public function getAttachments(): array {
		return $this->attachments;
	}

	/**
	 * 新建校验：标题必填、作者取当前用户（匿名投稿为 0）、发布态由 PPC 裁决。
	 * @param array<string, mixed> $post post 分区
	 * @param PostPermissionController $ppc 当前内容类型的权限控制器
	 * @return array<string, mixed>
	 */
	private function validateCreate( array $post, PostPermissionController $ppc ): array {
		$title = $this->getTextField( $post, 'post_title' );
		if ( $title === '' ) {
			throw HttpException::validationError( array( 'post_title' => __( 'post_title is required', 'wkr' ) ) );
		}

		$type = $this->getTextField( $post, 'post_type' );
		$type = $type !== '' ? $type : 'post';

		$postData                = $this->filterWritableFields( $post );
		$postData['post_title']  = $title;
		$postData['post_type']   = $type;
		$postData['post_status'] = $ppc->resolveStatus( $post, 0 );
		$postData['post_author'] = $this->currentUser?->id ?? 0;

		return array( 'id' => 0, 'post' => $postData );
	}

	/**
	 * 更新校验：发布态由 PPC 裁决；可写字段收窄到前端契约，作者、密码与排序不接受请求输入。
	 * @param array<string, mixed> $post post 分区
	 * @param int $id 文章 ID
	 * @param PostPermissionController $ppc 当前内容类型的权限控制器
	 * @return array<string, mixed>
	 */
	private function validateUpdate( array $post, int $id, PostPermissionController $ppc ): array {
		// 与新建对齐：只要提交了标题就不能为空，避免把已发布内容更新成空白标题。
		if ( array_key_exists( 'post_title', $post ) && $this->getTextField( $post, 'post_title' ) === '' ) {
			throw HttpException::validationError( array( 'post_title' => __( 'post_title is required', 'wkr' ) ) );
		}

		$postData = $this->filterWritableFields( $post );

		// 编辑 revision 只改正文，状态固定 pending：发布须走 update-status 审核并恢复到原文，
		// 不能在这里借管理员的 publish_posts 把副本自己置为公开态。
		if ( (string) $this->post['post_type'] === 'revision' ) {
			$postData['post_status'] = 'pending';
		} else {
			$postData['post_status'] = $ppc->resolveStatus( $post, $id );
		}

		return array( 'id' => $id, 'post' => $postData );
	}

	/**
	 * 按白名单裁剪 post 分区，丢弃客户端不应写入的管理列（作者、密码、排序等）。
	 * @param array<string, mixed> $post post 分区
	 * @return array<string, mixed> 仅含可写列
	 */
	private function filterWritableFields( array $post ): array {
		$result = array();
		foreach ( static::WRITABLE_COLUMNS as $column ) {
			if ( array_key_exists( $column, $post ) ) {
				$result[ $column ] = $post[ $column ];
			}
		}

		return $result;
	}

	/**
	 * 校验状态为可写目标，拦下 trash / inherit / auto-draft 等内部态与任意字符串，
	 * 避免文章落库后前后台都查不到。
	 *
	 * @param string $status 请求提交态或 PPC 裁决后的终态
	 * @return void 无返回值，非法状态抛 422
	 */
	private function guardStatus( string $status ): void {
		if ( ! PostStatuses::isWritable( $status ) ) {
			throw HttpException::validationError( array( 'post_status' => __( 'Invalid post status', 'wkr' ) ) );
		}
	}

	/**
	 * 校验 term 分区的分类法是否绑定当前内容类型。
	 * 匿名投稿与登录用户同样支持 term / meta / wnd_meta 分区；空键与 wnd_meta 容器键
	 * 由 Service 静默忽略，附件归属子键按附件表登记保护。
	 *
	 * @param string $postType 归属判断所用的内容类型
	 * @return void 无返回值，分类法不归属抛 422
	 */
	private function guardTermTaxonomies( string $postType ): void {
		if ( ! is_array( $this->term ) || $this->term === array() ) {
			return;
		}

		$allowed = PostTypes::getTaxonomiesFor( $postType );
		foreach ( array_keys( $this->term ) as $taxonomy ) {
			if ( ! in_array( (string) $taxonomy, $allowed, true ) ) {
				throw HttpException::validationError( array( 'term' => sprintf( __( 'Taxonomy %s is not available for this post type', 'wkr' ), (string) $taxonomy ) ) );
			}
		}
	}

	/**
	 * 取 term 分区归属判断所用的内容类型：revision 沿用原文的 post_type。
	 *
	 * @param array<string, mixed> $post 目标文章行
	 * @return string 原文内容类型；原文缺失返回空串使分类法校验拒绝
	 */
	private function resolvePartitionPostType( array $post ): string {
		if ( (string) $post['post_type'] !== 'revision' ) {
			return (string) $post['post_type'];
		}

		$source = ( new Posts() )->get( (int) $post['post_parent'] );

		return $source === null ? '' : (string) $source['post_type'];
	}

	/**
	 * 把属性中的分区拼成 Service 的值对象：post 字段平铺，meta 原样，wnd_meta 原样，term 改名为 terms。
	 * @return PostWriteData
	 */
	private function toServiceInput(): PostWriteData {
		$data = $this->postData;

		// null 表示请求未提交；meta / wnd_meta 空数组不改既有键值，term 空数组由 Service 清空关联。
		if ( is_array( $this->meta ) ) {
			$data['meta'] = $this->meta;
		}
		if ( is_array( $this->wndMeta ) ) {
			$data['wnd_meta'] = $this->wndMeta;
		}
		if ( is_array( $this->term ) ) {
			$data['terms'] = $this->term;
		}

		return PostWriteData::createFromFields( $data );
	}
}
