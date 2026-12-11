<?php
declare( strict_types=1 );

namespace App\Api\Module;

use App\Api\UserModuleApi;
use App\DB\Table\Posts;
use App\Http\HttpException;
use App\Schema\PostTypes;
use function __;
use function current_user_can;
use function sprintf;

/**
 * 文章编辑器入口模块：GET /api/module/post-editor。
 *
 * 本类是纯分发器，与 wnd-frontend 的 Wnd_Post_Form_Vue 同构：只做权限校验与
 * 按类型解析表单，不承载表单本体。类型专属表单是普通模块类，约定路径
 * /api/module/post-editor/{type}，核心为内置类型各落一类（PostEditor\Post、
 * PostEditor\Page），主题为自定义类型落 App\Theme\Api\Module\PostEditor\{Type}；
 * 类型无表单实现时显式 404，不静默回落。
 *
 * 表单装载与保存由前端脚本复用既有接口——GET /api/query/post/edit（无 post_id
 * 时发放当前用户的 auto-draft）、POST /api/action/post/insert、/action/post/delete，
 * 公共逻辑在 assets/post-editor.js 构建器。面板外壳经 wkr_admin_menu 把本模块挂进
 * 菜单，列表编辑入口复用同一 modulePath。
 */
final class PostEditor extends UserModuleApi {
	/** @var array<int, string> 编辑逻辑在公共构建器 assets/post-editor.js，须先于入口脚本加载。 */
	protected array $deps = array( '/assets/post-editor.js' );

	/**
	 * 编辑态校验对象级 edit_post；新建态无需校验（装载接口发放草稿前另过门禁）。
	 * @param array<string, mixed> $params 模块参数：post_id（编辑态）、post_type（新建态）
	 * @return void 无返回值，不可编辑抛 403 / 404，类型非法抛 400
	 */
	#[\Override]
	protected function check( array $params ): void {
		$type = isset( $params['post_type'] ) ? (string) $params['post_type'] : '';

		if ( $type !== '' && ! PostTypes::has( $type ) ) {
			throw HttpException::badRequest( 'invalid_post_type', sprintf( __( 'Invalid post type: %s', 'wkr' ), $type ) );
		}

		$postId = isset( $params['post_id'] ) ? (int) $params['post_id'] : 0;

		if ( $postId <= 0 ) {
			return;
		}

		$post = ( new Posts() )->get( $postId );

		if ( $post === null ) {
			throw HttpException::notFound( 'not_found', __( 'Post not found', 'wkr' ) );
		}

		if ( ! current_user_can( 'edit_post', (int) $post['post_author'] ) ) {
			throw HttpException::forbidden( 'forbidden', __( 'Not allowed to edit this post', 'wkr' ) );
		}
	}

	/**
	 * 解析类型并返回表单模块路径：编辑态从文章行归位 post_type（同 wnd 的
	 * get_file_path），revision 按 post_parent 取原文类型，新建态取参数、缺省 post。
	 * 查找顺序：主题类 → 核心类；类型无表单实现抛 404，不静默回落。
	 * @param array<string, mixed> $params 模块参数
	 * @return array{template: string, data: array<string, mixed>}
	 */
	#[\Override]
	protected function build( array $params ): array {
		$type   = isset( $params['post_type'] ) ? (string) $params['post_type'] : '';
		$postId = isset( $params['post_id'] ) ? (int) $params['post_id'] : 0;

		if ( $postId > 0 && $type === '' ) {
			$post = ( new Posts() )->get( $postId );

			if ( $post !== null ) {
				$type = $this->contentTypeOf( $post );
			}
		}

		$type = $type !== '' ? $type : 'post';

		return array(
			'template' => static::renderTemplate(),
			'data'     => array(
				'post_id'        => $postId,
				'post_type'      => $type,
				'form_module'    => $this->formModulePath( $type ),
				'confirm_delete' => __( 'Delete this post?', 'wkr' ),
				'saved_text'     => __( 'Saved', 'wkr' ),
			),
		);
	}

	/**
	 * 取文章的内容类型：revision 沿用原文的 post_type，待审副本不单独落表单。
	 * 与 Query\Post\Edit 的归位一致，原文缺失时保留 revision 由分发阶段报无表单。
	 * @param array<string, mixed> $post 文章行
	 * @return string 内容类型
	 */
	private function contentTypeOf( array $post ): string {
		$type = (string) $post['post_type'];

		if ( $type !== 'revision' ) {
			return $type;
		}

		$source = ( new Posts() )->get( (int) $post['post_parent'] );

		return $source === null ? $type : (string) $source['post_type'];
	}

	/**
	 * 按声明类型解析类型专属表单模块路径：主题类优先（路径带 extra 前缀），
	 * 其次核心类。类型段经短横线转 PascalCase 定位类，路径保持原文供前端请求。
	 * @param string $postType 已声明的内容类型
	 * @return string 类型专属表单模块路径
	 * @throws HttpException 类型无表单实现时抛 404
	 */
	private function formModulePath( string $postType ): string {
		$parts  = explode( '-', $postType );
		$suffix = implode( '\\', array_map( 'ucfirst', $parts ) );
		$path   = implode( '/', $parts );

		if ( class_exists( 'App\\Theme\\Api\\Module\\PostEditor\\' . $suffix ) ) {
			return 'extra/post-editor/' . $path;
		}

		if ( class_exists( 'App\\Api\\Module\\PostEditor\\' . $suffix ) ) {
			return 'post-editor/' . $path;
		}

		throw HttpException::notFound( 'form_not_found', sprintf( __( 'No form module for post type: %s', 'wkr' ), $postType ) );
	}
}
