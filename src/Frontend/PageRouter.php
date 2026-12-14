<?php
declare( strict_types=1 );

namespace App\Frontend;

use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Schema\ContentSchema;
use App\Schema\Taxonomies;

/**
 * 用户前端与管理面板的 HTML 页面路由。
 *
 * 路径只负责定位页面模板：管理面板走 ADMIN_PATH 定义的目录，全域名共用；
 * 用户前端走 themes/{主题}/，主题由启动期 WKR_THEME 决定。
 * 两段的路径第一段是 taxonomy 或主题 config.php 配的 URL 段，第二段是 slug 或 ID / post_name；
 * 一段的路径交给声明为根目录的 post_type 按 post_name 匹配。
 */
final class PageRouter {
	/** 管理面板路径：URL 前缀与站点根目录下的模板目录名共用这一处定义。 */
	public const ADMIN_PATH = '/dashboard';

	/** 系统设置路径：独立于管理面板，仅管理员可访问。 */
	public const SETTINGS_PATH = '/settings';

	/** 分页页码上限：超出抛 HttpException 由 Application 转成 400。 */
	private const MAX_PAGED = 1000;

	private readonly ContentResolver $resolver;

	/**
	 * @param ?ContentResolver $resolver 数据查询封装，缺省按当前连接创建
	 */
	public function __construct( ?ContentResolver $resolver = null ) {
		$this->resolver = $resolver ?? new ContentResolver();
	}

	/**
	 * 分发前端请求：首页、分类列表、内容详情与 404。
	 * @param Request $request 当前请求
	 * @return Response 页面 HTML 响应
	 */
	public function dispatch( Request $request ): Response {
		$path = $request->path();

		if ( static::isAdminPath( $path ) ) {
			return $this->renderAdmin( $request );
		}

		if ( static::isSettingsPath( $path ) ) {
			return $this->renderSettings( $request );
		}

		$segments = static::split( $path );

		if ( $segments === array() ) {
			return $this->renderHome( $request );
		}

		if ( count( $segments ) === 1 ) {
			$response = $this->renderRootPage( $request, $segments[0] );

			if ( $response !== null ) {
				return $response;
			}
		}

		if ( count( $segments ) === 2 ) {
			$response = $this->renderArchiveOrDetail( $request, $segments[0], $segments[1] );

			if ( $response !== null ) {
				return $response;
			}
		}

		return $this->renderNotFound( $request );
	}

	/**
	 * 首页：固定使用主题的 pages/index.php。
	 * @param Request $request 当前请求
	 * @return Response 首页 HTML 响应
	 */
	private function renderHome( Request $request ): Response {
		$paged = static::paged( $request );
		$vars = static::makeVars( $request, 'home', array( 'paged' => $paged ), false );
		$page = $this->resolver->getPostsForHome( ContentSchema::getHomePostTypes(), ContentSchema::getHomePerPage(), $paged );
		$vars = static::withPage( $vars, $page, $paged );

		return PageRenderer::renderTheme( Theme::getRootPath() . '/pages/index.php', $vars );
	}

	/**
	 * 单段路径：按主题声明为根目录的 post_type 与 post_name 查页面。
	 * @param Request $request 当前请求
	 * @param string $slug URL 中的 post_name
	 * @return ?Response 匹配成功返回页面响应，未匹配返回 null
	 */
	private function renderRootPage( Request $request, string $slug ): ?Response {
		$types = Permalink::rootPostTypes();

		if ( $types === array() ) {
			return null;
		}

		$post = $this->resolver->getRootPost( $types, $slug );

		if ( $post === null ) {
			return null;
		}

		return $this->renderSingle( $request, (string) $post['post_type'], array( 'slug' => $slug ), $post );
	}

	/**
	 * 两段路径：按主题声明判定 taxonomy 列表或 post_type 详情，再查数据；
	 * 未声明段、标识形态不符或数据不存在时返回 null，由分发入口转 404。
	 *
	 * taxonomy 与 URL 段同名时 taxonomy 优先，该类型的详情页不可达。
	 *
	 * @param Request $request 当前请求
	 * @param string $type 路径第一段，taxonomy 或主题声明的 URL 段
	 * @param string $value 路径第二段，taxonomy 的 slug 或 post_type 声明的唯一标识
	 * @return ?Response 匹配成功返回页面响应，未匹配返回 null
	 */
	private function renderArchiveOrDetail( Request $request, string $type, string $value ): ?Response {
		// taxonomy 与 URL 段同名时 taxonomy 优先，该类型的详情页不可达。
		if ( Taxonomies::has( $type ) ) {
			$term = $this->resolver->getTerm( $type, $value );

			if ( $term === null ) {
				return null;
			}

			$paged = static::paged( $request );
			$vars  = static::makeVars(
				$request,
				'archive',
				array(
					'taxonomy' => $type,
					'slug'     => $value,
					'paged'    => $paged,
				),
				false
			);
			foreach ( $vars['route']['params'] as $key => $param ) {
				$vars[ $key ] = $param;
			}

			$vars['term'] = $term;
			$page         = $this->resolver->getPostsForTerm( $term, Taxonomies::getPostTypesFor( $type ), ContentSchema::getArchivePerPage(), $paged );
			$vars         = static::withPage( $vars, $page, $paged );
			$file         = Theme::getRootPath() . '/pages/' . $type . '.php';

			if ( ! is_file( $file ) ) {
				$file = Theme::getRootPath() . '/pages/archive.php';
			}

			return PageRenderer::renderTheme( $file, $vars );
		}

		$postType = Permalink::typeForSegment( $type );

		if ( $postType === '' ) {
			return null;
		}

		$ident = Permalink::resolve( Permalink::identifierStyle( $postType ), $value );

		if ( $ident === null ) {
			return null;
		}

		$post = $this->resolver->getPost( $postType, $ident );

		if ( $post === null ) {
			return null;
		}

		return $this->renderSingle( $request, $postType, array( $ident['param'] => $value ), $post );
	}

	/**
	 * 详情页共用渲染：路由参数、meta / term 与模板定位由命中数据决定。
	 *
	 * @param Request $request 当前请求
	 * @param string $postType 命中的内容类型
	 * @param array<string, mixed> $params id 或 slug 路由参数
	 * @param array<string, mixed> $post 命中的文章行
	 * @return Response 详情页 HTML 响应
	 */
	private function renderSingle( Request $request, string $postType, array $params, array $post ): Response {
		$vars = static::makeVars(
			$request,
			'single',
			array( 'post_type' => $postType ) + $params,
			false
		);

		foreach ( $vars['route']['params'] as $key => $param ) {
			$vars[ $key ] = $param;
		}

		$vars['post']  = $post;
		$vars['meta']  = $this->resolver->getMetaForPost( (int) $post['ID'] );
		$vars['terms'] = $this->resolver->getTermsForPost( (int) $post['ID'], Taxonomies::getNames() );
		$file          = Theme::getRootPath() . '/pages/' . $postType . '.php';

		if ( ! is_file( $file ) ) {
			$file = Theme::getRootPath() . '/pages/single.php';
		}

		return PageRenderer::renderTheme( $file, $vars );
	}

	/**
	 * 管理面板：ADMIN_PATH 及其子路径统一渲染面板入口，不参与主题切换。
	 * 登录态由全局权限函数给出，模板不读 cookie；所有注册用户都能进入。
	 *
	 * @param Request $request 当前请求
	 * @return Response 面板 HTML 响应
	 */
	private function renderAdmin( Request $request ): Response {
		$vars = static::makeVars(
			$request,
			'admin',
			array( 'segments' => static::split( $request->path() ) ),
			true
		);
		$vars['adminPath'] = static::ADMIN_PATH;
		$vars['loggedIn']  = is_user_logged_in();

		return PageRenderer::render( dirname( __DIR__, 2 ) . static::ADMIN_PATH . '/index.php', $vars );
	}

	/**
	 * 系统设置页：独立外壳，只给管理员；配置组由 GET group 选择，模板加载对应表单。
	 *
	 * @param Request $request 当前请求
	 * @return Response 设置页 HTML 响应，非管理员 403
	 */
	private function renderSettings( Request $request ): Response {
		if ( ! current_user_can( 'manage_options' ) ) {
			return Response::raw( '<h1>403</h1>', 'text/html; charset=utf-8', 403 );
		}

		$vars = static::makeVars(
			$request,
			'settings',
			array( 'group' => $request->queryString( 'group', '' ) ?? '' ),
			false
		);
		$vars['settingsPath'] = static::SETTINGS_PATH;

		return PageRenderer::render( dirname( __DIR__, 2 ) . static::SETTINGS_PATH . '/index.php', $vars );
	}

	/**
	 * 404：使用主题自己的 pages/404.php，缺失时由渲染器给简易正文。
	 * @param Request $request 当前请求
	 * @return Response 404 HTML 响应
	 */
	private function renderNotFound( Request $request ): Response {
		$vars = static::makeVars( $request, 'not_found', array(), false );

		return PageRenderer::renderTheme( Theme::getRootPath() . '/pages/404.php', $vars, 404 );
	}

	/**
	 * 模板变量的固定骨架；内容类型专属参数由调用方补进去。
	 *
	 * @param Request $request 当前请求
	 * @param string $type 路由类型：home / archive / single / admin / not_found
	 * @param array<string, mixed> $params 路由参数
	 * @param bool $isAdmin 是否管理面板
	 * @return array<string, mixed> 模板变量
	 */
	private static function makeVars( Request $request, string $type, array $params, bool $isAdmin ): array {
		return array(
			'request' => $request,
			'theme'   => Theme::getName(),
			'isAdmin' => $isAdmin,
			'route'   => array(
				'path'   => $request->path(),
				'type'   => $type,
				'params' => $params,
			),
		);
	}

	/**
	 * 读取分页页码；非正整数回落第一页，超出上限直接抛 400。
	 * 上限挡住天文页码：不生成超大 OFFSET 查询，也不让这类页码进缓存键撑大键空间。
	 *
	 * @throws HttpException 页码超出 MAX_PAGED 上限时抛出，由 Application 转成 400。
	 */
	private static function paged( Request $request ): int {
		$raw = $request->queryString( 'paged', '1' );

		if ( $raw === null || ! ctype_digit( $raw ) ) {
			return 1;
		}

		$paged = (int) $raw;

		if ( $paged < 1 ) {
			return 1;
		}

		if ( $paged > static::MAX_PAGED ) {
			throw HttpException::badRequest( 'invalid_paged', 'paged 必须是 1 到 ' . static::MAX_PAGED . ' 之间的整数' );
		}

		return $paged;
	}

	/**
	 * 把列表查询结果与页码写进模板变量；首页与分类页共用。
	 * @param array<string, mixed> $vars 模板变量
	 * @param array{items: array<int, array<string, mixed>>, has_more: bool} $page 查询结果
	 * @param int $paged 当前页码
	 * @return array<string, mixed> 补齐分页字段的模板变量
	 */
	private static function withPage( array $vars, array $page, int $paged ): array {
		$vars['posts']    = $page['items'];
		$vars['paged']    = $paged;
		$vars['has_more'] = $page['has_more'];

		return $vars;
	}

	/**
	 * 管理面板路径识别；Application 的入口分流也用这一处规则。
	 * @param string $path 请求路径
	 * @return bool 是否管理面板路径
	 */
	public static function isAdminPath( string $path ): bool {
		return $path === static::ADMIN_PATH || str_starts_with( $path, static::ADMIN_PATH . '/' );
	}

	/**
	 * 系统设置路径识别；Application 的入口分流也用这一处规则。
	 * @param string $path 请求路径
	 * @return bool 是否系统设置路径
	 */
	public static function isSettingsPath( string $path ): bool {
		return $path === static::SETTINGS_PATH || str_starts_with( $path, static::SETTINGS_PATH . '/' );
	}

	/**
	 * 拆成非空路径段并解码；路径首尾的斜杠不参与匹配。
	 *
	 * 模板链接生成时对 slug 做 rawurlencode()，这里必须对称解码后才能查库。
	 * 用 rawurldecode() 保留路径里的加号原义，与查询串的加号表示空格不同。
	 *
	 * @param string $path 请求路径
	 * @return array<int, string> 解码后的路径段列表
	 */
	private static function split( string $path ): array {
		$segments = array();

		foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
			if ( $segment !== '' ) {
				$segments[] = rawurldecode( $segment );
			}
		}

		return $segments;
	}
}
