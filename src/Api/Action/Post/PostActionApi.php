<?php
declare( strict_types=1 );

namespace App\Api\Action\Post;

use App\Api\ActionApi;
use App\Auth\Auth;
use App\Auth\AuthUser;
use App\DB\Table\Posts;
use App\Http\HttpException;
use App\Http\Request;
use function apply_filters;
use function __;

/**
 * post 写动作基类：承载写入链路的流程控制，是 HTTP 侧唯一的权限与规则入口。
 *
 * 职责边界（对齐 wnd-frontend 的 Wnd_Insert_Post 设计）：
 * - 解析请求体的结构化分区（post / meta / term），Service 只接收已解析的输入；
 * - 发布策略（谁能发布、未指定时的默认状态）在动作层按常规发布模型实现，
 *   wkr_insert_post_status / wkr_can_insert_post 等钩子是常规情况之外的部署定制点；
 * - 对象级权限（能否改/删这篇）由子类用已装载的 $post 作者归属判断；
 * - 新建（投稿）放行匿名，落 pending、作者 0；更新与删除需要登录，子类经 $currentUser 取当前用户。
 *
 * 当前用户由 Application::handle() 解析、BaseApi::handle() 记为属性；目标文章由 loadPost()
 * 读取一次记为属性，权限判断与 Service 更新共用同一份行，不在各动作里重复查库。
 * 本类不写库、不拼字段；SQL 与字段落库交给 Service，缓存失效已在 Row 基类收口。
 */
abstract class PostActionApi extends ActionApi {
	/** 发布态列表：公开发布及定时发布，写入需要 publish_posts 能力；private 是私密状态，按非公开状态处理。 */
	protected const PUBLIC_STATES = array( 'publish', 'future' );

	/** 目标文章行，由 loadPost() 装载；新建为 null。 */
	protected ?array $post = null;

	/**
	 * 解析请求令牌并写入 $currentUser；匿名不报错。
	 *
	 * Application::handle() 已解析过身份时命中缓存不查库；独立走 Router 分发时由本方法补齐。
	 * @param Request $request 当前请求
	 * @return void 无返回值，匿名不报错
	 */
	protected function resolveUser( Request $request ): void {
		$this->currentUser = Auth::resolveUser( $request, $this->database );
	}

	/**
	 * 当前登录用户，未登录抛 401（更新与删除必须登录）。
	 * @return AuthUser 当前登录用户
	 */
	protected function requireCurrentUser(): AuthUser {
		if ( $this->currentUser === null ) {
			throw HttpException::unauthorized( 'unauthorized', __( 'Login required', 'wkr' ) );
		}

		return $this->currentUser;
	}

	/**
	 * 读取目标文章并记为属性，重复调用不重复查库。
	 *
	 * ID 来自请求体 post.ID，是命令的输入参数。端点是真实存在的，只是传入的 ID 指向不存在的记录，
	 * 属于向存在的端点发送了错误参数，抛 400 badRequest，而不是 404。
	 * 404 只用于端点/资源本身找不到；action 不按 ID 定位端点，ID 仅是参数。
	 * @param int $postId 文章 ID
	 * @return array<string, mixed> 文章行
	 */
	protected function loadPost( int $postId ): array {
		if ( $this->post !== null && (int) $this->post['ID'] === $postId ) {
			return $this->post;
		}

		$post = ( new Posts() )->get( $postId );
		if ( $post === null ) {
			throw HttpException::badRequest( 'post_not_found', __( 'Post not found', 'wkr' ) );
		}

		$this->post = $post;

		return $post;
	}

	/**
	 * 把请求体按语义切成三个分区：post 主表字段、meta、term。
	 *
	 * wnd 用字段名前缀（_post_ / _meta_ / _term_）切分，wp-worker 前端是自家人，
	 * 改用结构化 JSON 分区，语义一致。原生 meta 与自定义 meta 在本项目都落 wp_postmeta，
	 * 故暂不区分，统一并入 meta。
	 *
	 * @return array{post: array<string, mixed>, meta: array<string, mixed>, term: array<string, mixed>}
	 */
	protected function parsePartitions( Request $request ): array {
		$body = $request->getBodyData();

		return array(
			'post' => isset( $body['post'] ) && is_array( $body['post'] ) ? $body['post'] : array(),
			'meta' => isset( $body['meta'] ) && is_array( $body['meta'] ) ? $body['meta'] : array(),
			'term' => isset( $body['term'] ) && is_array( $body['term'] ) ? $body['term'] : array(),
		);
	}

	/**
	 * 允许通过接口写入的内容类型，默认内置 post / page，由部署 filter 扩展。
	 *
	 * @return array<int, string>
	 */
	protected function allowedTypes(): array {
		return (array) apply_filters( 'wkr_allowed_post_types', array( 'post', 'page' ) );
	}

	/**
	 * 内容类型必须在白名单内，未知类型 400。
	 * @param string $postType 待校验的内容类型
	 * @return void 无返回值，非法类型抛 400
	 */
	protected function guardTypeAllowed( string $postType ): void {
		if ( ! in_array( $postType, $this->allowedTypes(), true ) ) {
			throw HttpException::badRequest( 'invalid_post_type', sprintf( __( 'Invalid post type: %s', 'wkr' ), $postType ) );
		}
	}

	/**
	 * 解析最终写入状态，计算出的默认值作为 wkr_insert_post_status 过滤器的第一参数，
	 * 部署可在挂载点挂回调覆盖（常规情况之外的定制点）。
	 *
	 * 默认策略（常规发布模型）：匿名投稿一律 pending；持有 publish_posts 的用户按
	 * 请求状态落库、未指定则直接 publish；普通用户公开发布态（publish / future）降级
	 * pending，private 及草稿等非公开状态尊重请求，支持暂存。
	 *
	 * @param array<string, mixed> $postFields post 分区
	 * @param int $postId 文章 ID，新建为 0
	 * @return string 写入 posts 表的 post_status
	 */
	protected function resolveStatus( array $postFields, int $postId ): string {
		$default = $this->defaultStatus( $postFields );

		return (string) apply_filters( 'wkr_insert_post_status', $default, $postFields, $postId );
	}

	/**
	 * 计算默认写入状态，策略见 resolveStatus()。
	 * @param array<string, mixed> $postFields post 分区
	 * @return string 默认 post_status
	 */
	private function defaultStatus( array $postFields ): string {
		$requested = (string) ( $postFields['post_status'] ?? '' );
		$user      = $this->currentUser;

		if ( $user === null ) {
			return 'pending';
		}

		if ( $user->can( 'publish_posts' ) ) {
			return $requested !== '' ? $requested : 'publish';
		}

		if ( $requested !== '' && ! in_array( $requested, self::PUBLIC_STATES, true ) ) {
			return $requested;
		}

		return 'pending';
	}

	/**
	 * 写入许可的部署级裁决：过滤器返回 status=0 时按 403 拒绝，默认无过滤器放行。
	 * @param array<string, mixed> $postFields post 分区
	 * @param int $postId 文章 ID，新建为 0
	 * @return void 无返回值，被拒抛 403
	 */
	protected function guardCanInsert( array $postFields, int $postId ): void {
		$verdict = (array) apply_filters( 'wkr_can_insert_post', array( 'status' => 1, 'msg' => '' ), $postFields, $postId );

		if ( (int) ( $verdict['status'] ?? 1 ) === 0 ) {
			$message = (string) ( $verdict['msg'] ?? __( 'Insert not allowed', 'wkr' ) );

			throw HttpException::forbidden( 'insert_denied', $message );
		}
	}

	/**
	 * 取分区里的整型 ID：支持 ID / id 两种键，缺失或非正返回 0（表示新建）。
	 * @param array<string, mixed> $postFields post 分区
	 * @return int 文章 ID，未提供或非法为 0
	 */
	protected function postIdFrom( array $postFields ): int {
		$raw = $postFields['ID'] ?? $postFields['id'] ?? null;

		return is_numeric( $raw ) ? (int) $raw : 0;
	}

	/**
	 * 取 post 分区里的字符串字段，未提供或非字符串返回空串。
	 * @param array<string, mixed> $postFields post 分区
	 * @param string $key 字段名
	 * @return string 去空白后的值
	 */
	protected function textField( array $postFields, string $key ): string {
		return isset( $postFields[ $key ] ) && is_string( $postFields[ $key ] ) ? trim( $postFields[ $key ] ) : '';
	}
}
