<?php
declare( strict_types=1 );

namespace App\Api\Action\Post;

use App\Api\ActionApi;
use App\DB\Table\Posts;
use App\Http\HttpException;
use App\Http\Request;
use App\Permission\PostPermissionController;
use function __;

/**
 * post 写动作基类：只承载三个动作共用的身份、目标文章与请求分区。
 *
 * 共用能力：
 * - 解析请求体的结构化分区（post / meta / wnd_meta / term），Service 只接收已解析的输入；
 * - 读取目标文章记为属性，权限判断与 Service 更新共用同一份行，不重复查库。
 *
 * 权限策略统一由 App\Permission\PostPermissionController 裁决：新建、编辑、更新、
 * 状态与删除各有对应检查方法，支持主题按内容类型覆盖；本基类不承载发布规则。
 *
 * 当前用户由 Application::handle() 解析、BaseApi::handle() 记为属性。
 * 本类不写库、不拼字段；SQL 与字段落库交给 Service，缓存失效已在 Row 基类收口。
 */
abstract class ActionApiPost extends ActionApi {
	/** 目标文章行，由 loadPost() 装载；新建为 null。 */
	protected ?array $post = null;

	/** 已解析的请求体分区，一次请求内复用，避免鉴权与校验各解析一次。 */
	private ?array $partitions = null;

	/** @var array<string, PostPermissionController> 请求内按内容类型缓存的 PPC 实例 */
	private array $permissionControllers = array();

	/**
	 * 按内容类型取 PPC 实例，同一类型在请求内只解析一次。
	 * 权限阶段与校验阶段因此共用同一实例，部署过滤器非幂等时也不会前后裁决不一致。
	 *
	 * @param string $postType 内容类型，空值按 post 处理
	 * @return PostPermissionController 当前内容类型的权限控制器
	 */
	protected function getPermissionController( string $postType = '' ): PostPermissionController {
		$type = $postType !== '' ? $postType : 'post';
		if ( ! isset( $this->permissionControllers[ $type ] ) ) {
			$this->permissionControllers[ $type ] = PostPermissionController::getInstance( $type );
		}

		return $this->permissionControllers[ $type ];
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
	 * 把请求体按语义切成四个分区：post 主表字段、meta、wnd_meta、term。
	 *
	 * 对齐 wnd 的字段名前缀（_post_ / _wpmeta_ / _meta_ / _term_）：wp-worker 前端是自家人，
	 * 改用结构化 JSON 分区，语义一一对应。meta 对应独立 wp_postmeta 行（_wpmeta_），
	 * wnd_meta 对应 wnd_meta 数组的扁平子键字典（_meta_），两者都落 wp_postmeta 但入口分开，
	 * 不接受在 meta 分区里提交嵌套的 wnd_meta 容器。
	 *
	 * meta 与 wnd_meta 均为增量写入，分区为 null 或空数组都保持现有数据、键值为 null 表示删该键；
	 * term 整组替换，未提交记为 null 保持不动，提交了空数组才代表清空关联。
	 * attachments 是正文引用的附件 ID 列表，原样保留供后期清理未使用附件，不参与文章写入。
	 *
	 * @return array{post: array<string, mixed>, meta: ?array<string, mixed>, wnd_meta: ?array<string, mixed>, term: ?array<string, mixed>, attachments: array<int, mixed>}
	 */
	protected function parsePartitions( Request $request ): array {
		if ( $this->partitions === null ) {
			$body = $request->getBodyData();

			$meta        = array_key_exists( 'meta', $body ) && is_array( $body['meta'] ) ? $body['meta'] : null;
			$wndMeta     = array_key_exists( 'wnd_meta', $body ) && is_array( $body['wnd_meta'] ) ? $body['wnd_meta'] : null;
			$term        = array_key_exists( 'term', $body ) && is_array( $body['term'] ) ? $body['term'] : null;
			$attachments = array_key_exists( 'attachments', $body ) && is_array( $body['attachments'] ) ? $body['attachments'] : array();

			$this->partitions = array(
				'post'        => isset( $body['post'] ) && is_array( $body['post'] ) ? $body['post'] : array(),
				'meta'        => $meta,
				'wnd_meta'    => $wndMeta,
				'term'        => $term,
				'attachments' => $attachments,
			);
		}

		return $this->partitions;
	}

	/**
	 * 取分区里的整型 ID：支持 ID / id 两种键，缺失或非正返回 0（表示新建）。
	 * @param array<string, mixed> $postFields post 分区
	 * @return int 文章 ID，未提供或非法为 0
	 */
	protected function getPostId( array $postFields ): int {
		$raw = $postFields['ID'] ?? $postFields['id'] ?? null;

		return is_numeric( $raw ) ? (int) $raw : 0;
	}

	/**
	 * 取 post 分区里的字符串字段，未提供或非字符串返回空串。
	 * @param array<string, mixed> $postFields post 分区
	 * @param string $key 字段名
	 * @return string 去空白后的值
	 */
	protected function getTextField( array $postFields, string $key ): string {
		return isset( $postFields[ $key ] ) && is_string( $postFields[ $key ] ) ? trim( $postFields[ $key ] ) : '';
	}
}
