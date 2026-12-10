<?php
declare( strict_types=1 );

namespace App\Api\Action\Post;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\PostService;
use function apply_filters;
use function is_user_logged_in;
use function __;

/**
 * POST /api/action/post/insert
 *
 * 新增或更新文章的统一写动作（对齐 Wnd_Insert_Post）：请求体带 post.ID 即更新，否则新建。
 * validate 阶段解析分区、判校验与类型/发布/可写性（不读库）；execute 阶段更新时读作者做
 * 对象级 edit_post 判断，再转交 PostService 一并写入正文、meta 与 term。
 */
final class Insert extends PostActionApi {
	// 匿名投稿可直接触发写库，按 IP 限流防刷；部署可用 wkr_rate_limit_params 按类名调整。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$partitions = $this->parsePartitions( $request );
		$post       = $partitions['post'];
		$id         = $this->postIdFrom( $post );

		$this->guardCanInsert( $post, $id );

		$result = $id <= 0 ? $this->validateCreate( $post ) : $this->validateUpdate( $post, $id );
		$result['meta'] = $partitions['meta'];
		$result['term'] = $partitions['term'];

		return $result;
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		$id          = (int) $input['id'];
		$serviceData = $this->toServiceInput( $input );

		if ( $id <= 0 ) {
			return array( 'ID' => ( new PostService() )->create( $serviceData ) );
		}

		if ( ! is_user_logged_in() ) {
			throw HttpException::unauthorized( 'unauthorized', __( 'Login required', 'wkr' ) );
		}
		$this->loadPost( $id );

		if ( ! $this->currentUser->can( 'edit_post', (int) $this->post['post_author'] ) ) {
			throw HttpException::forbidden( 'forbidden', __( 'Not allowed to edit this post', 'wkr' ) );
		}

		$service = new PostService();
		if ( $this->shouldDeferToRevision( $serviceData ) ) {
			return array( 'ID' => $service->saveRevision( $id, $serviceData, $this->post ) );
		}

		$service->update( $id, $serviceData, $this->post );

		return array( 'ID' => $id );
	}

	/**
	 * 已发布内容改落 pending 且提交者无发布权限时，改写进待审副本而非原文。
	 * 对齐 wnd 的 should_be_update_reversion：编辑副本自身时不重复派生。
	 * @param array<string, mixed> $serviceData 已解析的写入数据
	 * @return bool 需要走待审副本返回 true
	 */
	private function shouldDeferToRevision( array $serviceData ): bool {
		if ( (string) $this->post['post_type'] === 'revision' ) {
			return false;
		}
		if ( (string) $this->post['post_status'] !== 'publish' ) {
			return false;
		}
		if ( (string) ( $serviceData['post_status'] ?? '' ) !== 'pending' ) {
			return false;
		}

		return ! $this->currentUser->can( 'publish_posts' );
	}

	/**
	 * 新建校验：标题必填、类型白名单、作者取当前用户（匿名投稿为 0）、发布态由过滤器裁决。
	 * @param array<string, mixed> $post post 分区
	 * @return array<string, mixed>
	 */
	private function validateCreate( array $post ): array {
		$title = $this->textField( $post, 'post_title' );
		if ( $title === '' ) {
			throw HttpException::validationError( array( 'post_title' => __( 'post_title is required', 'wkr' ) ) );
		}

		$type = $this->textField( $post, 'post_type' );
		$type = $type !== '' ? $type : 'post';
		$this->guardTypeAllowed( $type );

		$post['post_title']  = $title;
		$post['post_type']   = $type;
		$post['post_status'] = $this->resolveStatus( $post, 0 );

		$post['post_author'] = $this->currentUser?->id ?? 0;

		return array( 'id' => 0, 'post' => $post );
	}

	/**
	 * 更新校验：发布态由过滤器裁决；post_type 一旦创建不可变，剔除请求传入值。
	 * @param array<string, mixed> $post post 分区
	 * @param int $id 文章 ID
	 * @return array<string, mixed>
	 */
	private function validateUpdate( array $post, int $id ): array {
		$post['post_status'] = $this->resolveStatus( $post, $id );
		unset( $post['post_type'] );

		return array( 'id' => $id, 'post' => $post );
	}

	/**
	 * 允许通过接口写入的内容类型，默认内置 post / page，由部署 filter 扩展。
	 *
	 * @return array<int, string>
	 */
	private function allowedTypes(): array {
		return (array) apply_filters( 'wkr_allowed_post_types', array( 'post', 'page' ) );
	}

	/**
	 * 内容类型必须在白名单内，未知类型 400。
	 * @param string $postType 待校验的内容类型
	 * @return void 无返回值，非法类型抛 400
	 */
	private function guardTypeAllowed( string $postType ): void {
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
	private function resolveStatus( array $postFields, int $postId ): string {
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

		if ( $requested !== '' && ! in_array( $requested, static::PUBLIC_STATES, true ) ) {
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
	private function guardCanInsert( array $postFields, int $postId ): void {
		$verdict = (array) apply_filters( 'wkr_can_insert_post', array( 'status' => 1, 'msg' => '' ), $postFields, $postId );

		if ( (int) ( $verdict['status'] ?? 1 ) === 0 ) {
			$message = (string) ( $verdict['msg'] ?? __( 'Insert not allowed', 'wkr' ) );

			throw HttpException::forbidden( 'insert_denied', $message );
		}
	}

	/**
	 * 把分区拼成 Service 期望的输入：post 字段平铺，meta 与 term 分别落到 meta、terms 键。
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function toServiceInput( array $input ): array {
		$data = (array) $input['post'];

		if ( is_array( $input['meta'] ) && $input['meta'] !== array() ) {
			$data['meta'] = $input['meta'];
		}
		if ( is_array( $input['term'] ) && $input['term'] !== array() ) {
			$data['terms'] = $input['term'];
		}

		return $data;
	}
}
