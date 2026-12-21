<?php
declare( strict_types=1 );

namespace App\Permission;

use App\Http\HttpException;
use App\Schema\PostStatuses;
use App\Schema\PostTypes;
use App\Service\PostService;
use function __;
use function apply_filters;
use function current_user_can;
use function is_user_logged_in;
use function wkr_get_post_edit_url;

/**
 * 文章发布管理权限：Post Permission Controller（PPC）。
 *
 * 对齐 wnd-frontend 的 Wnd_PPC：默认权限集中在一处，主题可按内容类型覆盖，
 * 部署可用 wkr_ppc_instance 替换实例。本类只判断权限与状态策略，不读文章、不写库；
 * 目标文章由调用方传入，身份解析与文章不存在仍由接口层负责。
 *
 * 默认权限（保持阶段 2 的既有行为）：
 * - 新建：登录用户可投稿，匿名投稿按现有门禁放行并落待审；
 * - 编辑 / 更新 / 状态 / 删除：按对象作者归属用 edit_post / delete_post 判断；
 * - 发布态（publication）需要 publish_posts；
 * - 可写类型由内容类型声明的 writable 决定，wkr_allowed_post_types 只用于收窄；
 * - 其它部署定制继续走 wkr_can_insert_post / wkr_insert_post_status。
 *
 * 主题覆盖：定义 App\Theme\Permission\PPC_{Type} 子类，Type 为内容类型的驼峰形式。
 */
class PostPermissionController {
	/** @var string 内容类型 */
	protected string $postType;

	/**
	 * @param string $postType 内容类型，空值按 post 处理
	 */
	public function __construct( string $postType ) {
		$this->postType = $postType !== '' ? $postType : 'post';
	}

	/**
	 * 按内容类型取权限控制器：主题子类优先，默认类兜底，部署过滤器最后裁决。
	 *
	 * @param string $postType 内容类型
	 * @return static 权限控制器实例
	 */
	public static function getInstance( string $postType ): static {
		$type       = $postType !== '' ? $postType : 'post';
		$themeClass = 'App\\Theme\\Permission\\PPC_' . static::classSuffix( $type );
		$instance   = class_exists( $themeClass ) ? new $themeClass( $type ) : new static( $type );

		$instance = apply_filters( 'wkr_ppc_instance', $instance, $type );
		if ( ! $instance instanceof static ) {
			throw HttpException::badRequest( 'invalid_ppc_instance', __( 'Invalid post permission controller', 'wkr' ) );
		}

		return $instance;
	}

	/**
	 * 内容类型到主题类名后缀：post 转 Post，radio_station 转 RadioStation。
	 *
	 * @param string $postType 内容类型
	 * @return string 驼峰后缀
	 */
	private static function classSuffix( string $postType ): string {
		$parts = preg_split( '/[^a-zA-Z0-9]+/', $postType, -1, PREG_SPLIT_NO_EMPTY );

		return implode( '', array_map( 'ucfirst', $parts === false ? array() : $parts ) );
	}

	/**
	 * 新建权限：类型必须在白名单内；默认允许匿名投稿，落待审由状态策略决定。
	 *
	 * @param array<string, mixed> $postFields post 分区
	 * @return void 无返回值，类型非法抛 400
	 */
	public function checkCreate( array $postFields ): void {
		$type = (string) ( $postFields['post_type'] ?? $this->postType );
		if ( $type === '' ) {
			$type = 'post';
		}

		$this->guardTypeAllowed( $type );
	}

	/**
	 * 编辑装载权限：登录后可打开自己的文章，他人内容按对象级 edit_post 判断。
	 *
	 * @param array<string, mixed> $post 目标文章行
	 * @return void 无返回值，匿名 401、越权 403
	 */
	public function checkEdit( array $post ): void {
		$this->requireLogin();
		$this->guardCanEditPost( $post );
	}

	/**
	 * 原文已有待审副本时禁止编辑装载，引导改去副本（对齐插件 Wnd_PPC::check_revision）。
	 *
	 * 单独成方法而非塞进 checkEdit：checkEdit 还被状态表单与附件上传复用，
	 * 那些场景装载原文不应被副本拦截；只有编辑数据入口调用本方法。
	 * 命名对齐插件 Wnd_PPC::check_revision 与本类 checkEdit 系列。
	 * 编辑副本自身时 post_parent 查不到子副本，不会误拦。
	 * 完整编辑链接由 wkr_get_post_edit_url() 生成，前端只消费。
	 *
	 * @param int $postId 文章 ID
	 * @return void 无返回值，存在待审副本抛 422 并附带编辑链接
	 */
	public function checkPendingRevision( int $postId ): void {
		$revisionId = ( new PostService() )->findLatestRevisionId( $postId );

		if ( $revisionId > 0 ) {
			throw HttpException::validationError(
				array( 'revision_edit_url' => wkr_get_post_edit_url( $revisionId ) ),
				__( 'Revision pending review', 'wkr' )
			);
		}
	}

	/**
	 * 更新权限：与编辑装载同一套对象级判断，写入裁决由 guardCanInsert() 单独调用。
	 *
	 * @param array<string, mixed> $post 目标文章行
	 * @return void 无返回值，匿名 401、越权 403
	 */
	public function checkUpdate( array $post ): void {
		$this->checkEdit( $post );
	}

	/**
	 * 删除权限：登录 + 对象级 delete_post。
	 *
	 * @param array<string, mixed> $post 目标文章行
	 * @return void 无返回值，匿名 401、越权 403
	 */
	public function checkDelete( array $post ): void {
		$this->requireLogin();

		if ( ! current_user_can( 'delete_post', (int) $post['post_author'] ) ) {
			throw HttpException::forbidden( 'forbidden', __( 'Not allowed to delete this post', 'wkr' ) );
		}
	}

	/**
	 * 状态更新权限：对象级编辑权之外，公开状态还需要 publish_posts。
	 *
	 * @param array<string, mixed> $post 目标文章行
	 * @param string $status 待写入状态
	 * @return void 无返回值，越权 403
	 */
	public function checkStatusUpdate( array $post, string $status ): void {
		$this->checkEdit( $post );
		$this->guardPublishableStatus( $status );
	}

	/**
	 * 无发布权用户修改已发布内容时，是否改写进待审副本。
	 *
	 * 只看原文状态与提交者能力，不看请求状态：请求 draft / private 等非公开状态
	 * 同样要待审，否则可以直接覆盖原文正文绕过审核。对齐 wnd 的
	 * should_be_update_reversion：编辑副本自身不重复派生。
	 *
	 * @param array<string, mixed> $post 原文行
	 * @param array<string, mixed> $postFields 校验后的 post 分区，留给主题策略参考
	 * @return bool 需要走待审副本返回 true
	 */
	public function shouldDeferRevision( array $post, array $postFields ): bool {
		if ( (string) $post['post_type'] === 'revision' ) {
			return false;
		}
		if ( (string) $post['post_status'] !== 'publish' ) {
			return false;
		}

		return ! $this->canPublish();
	}

	/**
	 * 待审副本禁止定时发布：future 到点公开的是副本而非原文，会让审核流失效。
	 * 供 status 与 insert 两个能写 revision 状态的入口共用。
	 *
	 * @param array<string, mixed> $post 目标文章行
	 * @param string $status 即将写入的状态
	 * @return void 无返回值，非法组合抛 422
	 */
	public function guardRevisionFuture( array $post, string $status ): void {
		if ( $status !== 'future' || (string) $post['post_type'] !== 'revision' ) {
			return;
		}

		throw HttpException::validationError( array( 'post_status' => __( 'future is not allowed for revision', 'wkr' ) ) );
	}

	/**
	 * 写入许可的部署裁决：过滤器返回 status=0 时按 403 拒绝。
	 *
	 * @param array<string, mixed> $postFields post 分区
	 * @param int $postId 文章 ID，新建为 0
	 * @return void 无返回值，被拒抛 403
	 */
	public function guardCanInsert( array $postFields, int $postId ): void {
		$verdict = (array) apply_filters( 'wkr_can_insert_post', array( 'status' => 1, 'msg' => '' ), $postFields, $postId );

		if ( (int) ( $verdict['status'] ?? 1 ) === 0 ) {
			$message = (string) ( $verdict['msg'] ?? __( 'Insert not allowed', 'wkr' ) );

			throw HttpException::forbidden( 'insert_denied', $message );
		}
	}

	/**
	 * 类型白名单：以内容类型声明的 writable 为准，部署过滤器只能收窄。
	 *
	 * @param string $postType 内容类型
	 * @return void 无返回值，非法类型抛 400
	 */
	public function guardTypeAllowed( string $postType ): void {
		$types = (array) apply_filters( 'wkr_allowed_post_types', PostTypes::getWritableNames() );

		if ( ! PostTypes::isWritable( $postType ) || ! in_array( $postType, $types, true ) ) {
			throw HttpException::badRequest( 'invalid_post_type', sprintf( __( 'Invalid post type: %s', 'wkr' ), $postType ) );
		}
	}

	/**
	 * 当前用户能否置为公开状态；待审副本策略也复用这一判断。
	 *
	 * @return bool 持有 publish_posts 返回 true
	 */
	public function canPublish(): bool {
		return current_user_can( 'publish_posts' );
	}

	/**
	 * 解析最终写入状态：默认策略之外留给 wkr_insert_post_status 覆盖。
	 *
	 * @param array<string, mixed> $postFields post 分区
	 * @param int $postId 文章 ID，新建为 0
	 * @return string 最终写入 posts 表的状态
	 */
	public function resolveStatus( array $postFields, int $postId ): string {
		$default = $this->defaultStatus( $postFields );
		$status  = (string) apply_filters( 'wkr_insert_post_status', $default, $postFields, $postId );

		// 过滤器或主题子类可改写终态，落库前仍要复核发布能力：
		// future 是定时发布，到点自动公开，无发布权用户写入即绕过审核。
		$this->guardPublishableStatus( $status );

		return $status;
	}

	/**
	 * 发布态守卫：publication 属性为真的状态必须持有 publish_posts。
	 * future 由部署的定时机制到点转公开，等价于立即发布，不能作为待审内容落地。
	 *
	 * @param string $status 即将写入的状态
	 * @return void 无返回值，越权抛 403
	 */
	public function guardPublishableStatus( string $status ): void {
		if ( in_array( $status, PostStatuses::getPublicationNames(), true ) && ! $this->canPublish() ) {
			throw HttpException::forbidden( 'publish_denied', __( 'Publish capability required', 'wkr' ) );
		}
	}

	/**
	 * 计算默认状态：匿名 pending；可发布用户按请求或 publish；普通用户的公开状态降级 pending。
	 *
	 * @param array<string, mixed> $postFields post 分区
	 * @return string 默认状态
	 */
	protected function defaultStatus( array $postFields ): string {
		$requested = (string) ( $postFields['post_status'] ?? '' );

		if ( ! is_user_logged_in() ) {
			return 'pending';
		}
		if ( $this->canPublish() ) {
			return $requested !== '' ? $requested : 'publish';
		}
		if ( $requested !== '' && ! in_array( $requested, PostStatuses::getPublicationNames(), true ) ) {
			return $requested;
		}

		return 'pending';
	}

	/**
	 * 匿名写入一律 401：对象级判断之前先挡匿名，避免按 ID 存在性区分响应。
	 *
	 * @return void 无返回值，匿名抛 401
	 */
	public function requireLogin(): void {
		static::requireAuthenticated();
	}

	/**
	 * 匿名门禁的静态入口：动作层在装载文章前调用，不解析 PPC 实例、
	 * 不触发 wkr_ppc_instance，避免部署过滤器改变 401 判断。
	 *
	 * @return void 无返回值，匿名抛 401
	 */
	public static function requireAuthenticated(): void {
		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', __( 'Login required', 'wkr' ) );
		}
	}

	/**
	 * 对象级编辑权：作者本人或持有 manage_others 的角色可编辑。
	 *
	 * @param array<string, mixed> $post 目标文章行
	 * @return void 无返回值，越权抛 403
	 */
	private function guardCanEditPost( array $post ): void {
		if ( ! current_user_can( 'edit_post', (int) $post['post_author'] ) ) {
			throw HttpException::forbidden( 'forbidden', __( 'Not allowed to edit this post', 'wkr' ) );
		}
	}
}
