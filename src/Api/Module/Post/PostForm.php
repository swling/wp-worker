<?php
declare( strict_types=1 );

namespace App\Api\Module\Post;

use App\Api\ModuleApiVue;
use App\DB\Table\Posts;
use App\Frontend\Theme;
use App\Http\HttpException;
use App\Http\Request;
use App\Permission\PostPermissionController;
use App\Schema\PostTypes;
use App\Schema\Taxonomies;
use function __;

/**
 * Post 表单模块：GET /api/module/post/post-form?post_type=post 或 ?post_id=12
 *
 * 放在 Post/ 业务域子目录：模块数量增长后按内容域分组，不在 Module 根目录堆积。
 * 照搬插件 Wnd_Post_Form_Vue 的「按内容类型选 Vue 表单」机制：
 * - 带 post_id 时读文章取真实 post_type（revision 取原文类型），并按对象级 edit_post 鉴权；
 *   不带 id 时用请求里的 post_type（缺省 post），按类型门禁校验新建。
 * - 模板路径按「具体类型优先、默认 post 表单兜底」解析，同一路径主题目录优先于核心目录：
 *     主题 post/post-form-{type}.vue → 核心 post/post-form-{type}.vue → 主题 post/post-form-post.vue → 核心 post/post-form-post.vue
 *   主题因此既能覆盖某个类型的表单，也能只提供一份通用兜底表单；未声明专用模板的类型
 *   自动落到 post/post-form-post.vue，不再像插件那样因找不到模板直接 500。
 * - 本类只下发 module_data 与选模板，不写 HTML；表单 HTML 与内联挂载脚本在
 *   src/Api/ModuleVue/post/*.vue 中，提交走 wkr_action('post/insert')。
 */
class PostForm extends ModuleApiVue {
	/** 所有类型共用的兜底模板：与插件的 post-form-post.vue 同名，放在 post 业务域子目录。 */
	private const DEFAULT_TEMPLATE = 'post/post-form-post.vue';

	/** 编辑目标 ID，0 表示新建。 */
	private int $editingPostId = 0;

	/** 鉴权阶段解析出的内容类型，模板选择复用，避免二次查库。 */
	private string $resolvedType = '';

	/**
	 * 鉴权：匿名先挡，带 id 的对象级校验交给 PPC；新建只做类型与写入门禁。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，鉴权失败抛 401 / 403 / 400 / 404
	 */
	#[\Override]
	protected function checkAccess( Request $request ): void {
		PostPermissionController::requireAuthenticated();

		$postId = $this->readPostId( $request );
		if ( $postId > 0 ) {
			$post = ( new Posts() )->get( $postId );
			if ( $post === null ) {
				throw HttpException::notFound( 'not_found', __( 'Post not found', 'wkr' ) );
			}

			PostPermissionController::getInstance( (string) $post['post_type'] )->checkEdit( $post );
			$this->editingPostId = $postId;
			$this->resolvedType  = $this->sourceType( $post );

			return;
		}

		$type = $this->normalizeType( (string) ( $request->getQueryString( 'post_type' ) ?? $request->getQueryString( 'type' ) ?? 'post' ) );
		if ( ! PostTypes::has( $type ) ) {
			throw HttpException::badRequest( 'invalid_post_type', sprintf( __( 'Invalid post type: %s', 'wkr' ), $type ) );
		}

		$ppc = PostPermissionController::getInstance( $type );
		$ppc->guardCanInsert( array( 'post_type' => $type ), 0 );
		$ppc->checkCreate( array( 'post_type' => $type ) );
		$this->resolvedType = $type;
	}

	/**
	 * 下发给模板的 module_data：目标 ID、类型与该类型的分类法字段声明。
	 * 文案在此服务端翻译，模板不跑 PHP。
	 *
	 * @return array<string, mixed> 前端初始化数据
	 */
	#[\Override]
	protected function buildModuleData(): array {
		$type = $this->templatePostType();

		// 表单控件由分类法声明决定：层级走 MultiLevelDropdown，非层级走 TagsInput。
		$taxonomies = array();
		foreach ( PostTypes::getTaxonomiesFor( $type ) as $taxonomy ) {
			$taxonomies[] = array(
				'name'         => $taxonomy,
				'label'        => __( Taxonomies::getLabel( $taxonomy ), Taxonomies::getTextDomain( $taxonomy ) ),
				'hierarchical' => Taxonomies::isHierarchical( $taxonomy ),
			);
		}

		return array(
			'post_id'    => $this->editingPostId,
			'post_type'  => $type,
			'post_label' => __( PostTypes::getLabel( $type ), PostTypes::getTextDomain( $type ) ),
			'taxonomies' => $taxonomies,
			'i18n'       => array(
				'title'           => __( 'Title', 'wkr' ),
				'slug'            => __( 'Slug', 'wkr' ),
				'template'        => __( 'Template', 'wkr' ),
				'submit'          => __( 'Submit', 'wkr' ),
				'loading'         => __( 'Loading…', 'wkr' ),
				'excerpt'         => __( 'Excerpt', 'wkr' ),
				'postSlug'        => __( 'Post slug', 'wkr' ),
				'pageTemplate'    => __( 'Page template', 'wkr' ),
				'editingRevision' => __( 'Editing a revision', 'wkr' ),
				'reedit'          => __( 'Re-edit', 'wkr' ),
				'viewPost'        => __( 'View post', 'wkr' ),
			),
		);
	}

	/**
	 * 模板相对路径：按「具体类型 → 默认兜底」逐档查找，每档主题先于核心。
	 * 覆盖基类的类名推导，与插件 Wnd_Post_Form_Vue::get_file_path() 同一入口、多一点兜底。
	 *
	 * @return string 相对 ModuleVue 目录的模板路径
	 */
	#[\Override]
	protected function getTemplateRelPath(): string {
		$type     = $this->templatePostType();
		$specific = 'post/post-form-' . $type . '.vue';
		$root     = WKR_ROOT;
		$theme    = Theme::getName();

		foreach ( array( $specific, self::DEFAULT_TEMPLATE ) as $rel ) {
			if ( $theme !== '' && is_file( $root . '/themes/' . $theme . '/Api/ModuleVue/' . $rel ) ) {
				return $rel;
			}
			if ( is_file( $root . '/src/Api/ModuleVue/' . $rel ) ) {
				return $rel;
			}
		}

		// 两份模板都不存在时交回基类抛 500，错误信息里带上类型便于定位。
		return $specific;
	}

	/**
	 * 取模板选择用的内容类型：优先用鉴权阶段解析的结果，render() 旁路再读参数。
	 *
	 * @return string 已规范化的内容类型
	 */
	private function templatePostType(): string {
		if ( $this->resolvedType !== '' ) {
			return $this->resolvedType;
		}

		$raw  = (string) ( $this->args['post_type'] ?? $this->args['type'] ?? 'post' );
		$type = $this->normalizeType( $raw );

		return $type === '' ? 'post' : $type;
	}

	/**
	 * 读取编辑目标 ID：按 URL 参数定位，非法值当未传（新建）。
	 *
	 * @param Request $request 当前请求
	 * @return int 文章 ID，0 表示新建
	 */
	private function readPostId( Request $request ): int {
		$raw = $request->getQueryString( 'post_id' ) ?? $request->getQueryString( 'id' ) ?? '';
		if ( $raw === '' || ! ctype_digit( $raw ) ) {
			return 0;
		}

		return (int) $raw;
	}

	/**
	 * 内容类型只接受文件名安全的标识，防止拼进模板路径时越界。
	 *
	 * @param string $raw 原始类型名
	 * @return string 规范化后的类型名，非法返回空串
	 */
	private function normalizeType( string $raw ): string {
		$type = strtolower( trim( $raw ) );

		return preg_match( '/^[a-z0-9_-]+$/', $type ) === 1 ? $type : '';
	}

	/**
	 * 编辑 revision 时沿用原文的 post_type，保证分类法与表单模板不丢（对齐插件 wnd_is_revision）。
	 *
	 * @param array<string, mixed> $post 目标文章行
	 * @return string 内容类型
	 */
	private function sourceType( array $post ): string {
		if ( (string) $post['post_type'] !== 'revision' ) {
			return (string) $post['post_type'];
		}

		$source = ( new Posts() )->get( (int) $post['post_parent'] );

		return $source === null ? 'revision' : (string) $source['post_type'];
	}
}
