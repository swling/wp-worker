<?php
declare( strict_types=1 );

use App\Frontend\AssetUrl;
use App\Frontend\PageRouter;
use App\Frontend\Permalink;
use App\Frontend\SiteUrl;
use App\Frontend\Theme;
use App\Permission\PostQueryPermission;
use App\Schema\Taxonomies;
use App\SiteOptions;

/**
 * 主题模板的常用函数。
 *
 * 链接一律按当前主题 config.php 的 post_types 声明生成：详情 URL 的形态由 post_type 决定，
 * 分类 URL 只在已声明的 taxonomy 上生成。主题模板只输出 HTML，不拼接查询条件。
 */

/**
 * 取内容详情页 URL：按主题声明输出 /{post_type}/{id|post_name}，以 home_url() 为基准。
 *
 * @param array<string, mixed> $post posts 查询返回的文章行
 * @return string 详情 URL；类型未声明或标识缺失时返回空串
 */
function wkr_get_permalink( array $post ): string {
	$url = Permalink::buildPostUrl( (string) ( $post['post_type'] ?? '' ), $post );

	return $url !== '' ? home_url( $url ) : '';
}

/**
 * 取提交后的可查看链接：公开状态用普通详情 URL，非公开状态附 ?preview=true
 * 供作者或管理员查看。revision 未声明 URL 段，用原文类型段与自身标识拼链接。
 *
 * @param array<string, mixed> $post 已写入的文章行
 * @param string $segmentType 生成 URL 段用的内容类型；revision 传原文类型
 * @return string 预览 URL（以 home_url() 为基准）；类型未声明或标识缺失时返回空串
 */
function wkr_get_post_preview_url( array $post, string $segmentType = '' ): string {
	$type = $segmentType !== '' ? $segmentType : (string) ( $post['post_type'] ?? '' );
	$url  = Permalink::buildPostUrl( $type, $post );

	if ( $url === '' ) {
		return '';
	}

	$url = home_url( $url );

	if ( in_array( (string) ( $post['post_status'] ?? '' ), PostQueryPermission::publicStatuses(), true ) ) {
		return $url;
	}

	return $url . '?preview=true';
}

/**
 * 取 post 编辑深链：面板路径 + GET 参数（?module=...&post_id=...）。
 *
 * 用 GET 参数而非 hash，外壳 mounted 的 query_module 分支会直接 embed 模块；
 * 链接带面板绝对路径，从任意页面打开都能直达编辑表单。链接形式只在此处定义。
 *
 * @param int $postId 文章或副本 ID
 * @return string 面板编辑深链
 */
function wkr_get_post_edit_url( int $postId ): string {
	return home_url( PageRouter::ADMIN_PATH ) . '?module=post/post-form&post_id=' . $postId;
}

/**
 * 取分类页 URL：按主题声明输出 /{taxonomy}/{slug}。
 *
 * @param array<string, mixed> $term 含 taxonomy 与 slug 的 term 行
 * @return string 分类 URL（以 home_url() 为基准）；分类法未声明或别名缺失时返回空串
 */
function wkr_get_term_link( array $term ): string {
	$taxonomy = (string) ( $term['taxonomy'] ?? '' );

	if ( ! Taxonomies::has( $taxonomy ) ) {
		return '';
	}

	$slug = (string) ( $term['slug'] ?? '' );

	return $slug !== '' ? home_url( '/' . $taxonomy . '/' . rawurlencode( $slug ) ) : '';
}

/**
 * 把 meta 值列表转成可直接展示的字符串。
 *
 * 标量按原值输出，多个值用逗号连接，数组或对象用 JSON，便于展示序列化 meta。
 *
 * @param array<int, mixed> $values meta_key 对应的值列表
 * @return string 可直接放进 HTML 的字符串
 */
function wkr_meta_value( array $values ): string {
	$parts = array();

	foreach ( $values as $value ) {
		if ( is_scalar( $value ) ) {
			$parts[] = (string) $value;
			continue;
		}

		$parts[] = (string) json_encode( $value, JSON_UNESCAPED_UNICODE );
	}

	return implode( ', ', $parts );
}

/**
 * 输出可直接放进 href 的内容详情 URL。
 *
 * @param array<string, mixed> $post posts 查询返回的文章行
 * @return string HTML 转义后的 URL
 */
function wkr_permalink( array $post ): string {
	return htmlspecialchars( wkr_get_permalink( $post ), ENT_QUOTES, 'UTF-8' );
}

/**
 * 输出可直接放进 href 的分类 URL。
 *
 * @param array<string, mixed> $term 含 taxonomy 与 slug 的 term 行
 * @return string HTML 转义后的 URL
 */
function wkr_term_link( array $term ): string {
	return htmlspecialchars( wkr_get_term_link( $term ), ENT_QUOTES, 'UTF-8' );
}

/**
 * 取当前路径的分页地址：保留原有查询参数，替换 paged。
 *
 * @param int $page 目标页码
 * @return string 分页 URL（以 home_url() 为基准）；页码小于 1 返回空串
 */
function wkr_get_paged_url( int $page ): string {
	if ( $page < 1 ) {
		return '';
	}

	$uri      = (string) ( $_SERVER['REQUEST_URI'] ?? '/' );
	$parts    = explode( '?', $uri, 2 );
	$path     = $parts[0];
	$basePath = home_url( '', 'relative' );

	// 子目录部署时 REQUEST_URI 已含站点路径，先剥离再由 home_url() 统一补回，避免重复。
	if ( $basePath !== '' && ( $path === $basePath || str_starts_with( $path, $basePath . '/' ) ) ) {
		$relative = substr( $path, strlen( $basePath ) );
		$path     = $relative === '' ? '/' : $relative;
	}

	$query = array();

	if ( isset( $parts[1] ) ) {
		parse_str( $parts[1], $query );
	}

	$query['paged'] = $page;

	return home_url( $path ) . '?' . http_build_query( $query );
}

/**
 * 输出可直接放进 href 的分页地址。
 *
 * @param int $page 目标页码
 * @return string HTML 转义后的 URL
 */
function wkr_paged_url( int $page ): string {
	return htmlspecialchars( wkr_get_paged_url( $page ), ENT_QUOTES, 'UTF-8' );
}

/**
 * 取站点根网址，前端所有 URL 的统一基准（对齐 WordPress 的 home_url()）。
 *
 * 详情、分类、分页、面板、设置页与静态资源的 URL 都以它为锚点；
 * 静态资源另由 wkr_asset() 在此基准上做 CDN 改写。优先使用 config.php 的 app.home_url，
 * 未配置时按当前请求的 HTTP_HOST 与协议推导；CLI 且未配置时返回空串，URL 维持相对路径。
 *
 * @param string $path 可选的站内路径，省略开头斜杠时自动补齐
 * @param ?string $scheme 目标协议：http / https / relative，其余值按当前 SSL 状态或配置协议处理
 * @return string 根网址（无结尾斜杠），传 $path 时拼在后面
 */
function home_url( string $path = '', ?string $scheme = null ): string {
	return SiteUrl::homeUrl( $path, $scheme );
}

/**
 * 输出站内本地静态资源的 URL，附带文件修改时间作为版本戳。
 *
 * 入参为以 / 开头的站内路径，同时用作相对 WKR_ROOT 的磁盘路径（两者同形），
 * 覆盖 /assets、/themes/{主题} 等静态资源目录，主题自有资源也走此入口。
 * 根网址与 CDN 改写由 AssetUrl 统一处理；文件缺失时版本戳回落为 0。
 *
 * @param string $path 形如 /assets/... 或 /themes/{主题}/... 的站内路径
 * @return string 带 ?v= 版本戳的资源 URL，可直接放进 href/src
 */
function wkr_asset( string $path ): string {
	return AssetUrl::resolveUrl( $path ) . '?v=' . (string) ( filemtime( WKR_ROOT . $path ) ?: 0 );
}

/**
 * 触发 wkr_head 动作：对齐 wp_head()，函数本身不输出任何内容。
 *
 * 输出什么由挂载到 wkr_head 的回调决定，默认回调在 default-hooks.php 注册。
 * 调用方在 <head> 内调用一次，并传入当前 $view 供回调按页面决定输出。
 *
 * @param array<string, mixed> $view 当前模板变量
 */
function wkr_head( array $view = array() ): void {
	do_action( 'wkr_head', $view );
}

/**
 * wkr_head 默认回调：输出服务端下发的全局 JS 变量 wkr。
 *
 * @param array<string, mixed> $view 当前模板变量
 */
function wkr_head_global_data( array $view = array() ): void {
	$locale = wkr_locale();
	$lang   = $locale === 'zh_CN' ? 'zh_CN' : 'en';
	$data   = array(
		'ver'          => WKR_VER,
		'homeUrl'      => home_url(),
		'apiBase'      => home_url( '/api' ),
		'moduleApi'    => home_url( '/api/module' ),
		'queryApi'     => home_url( '/api/query' ),
		'actionApi'    => home_url( '/api/action' ),
		'locale'       => $locale,
		'lang'         => $lang,
		'theme'        => Theme::getName(),
		'adminPath'    => home_url( PageRouter::ADMIN_PATH ),
		'settingsPath' => home_url( PageRouter::SETTINGS_PATH ),
		'color'        => array(
			'primary' => SiteOptions::getPrimaryColor(),
			'second'  => SiteOptions::getSecondColor(),
		),
		'cdn'          => AssetUrl::clientConfig(),
	);

	$json = (string) json_encode(
		$data,
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
	);

	echo '<script>const wkr = ' . $json . ';</script>' . PHP_EOL;
}

/**
 * wkr_head 默认回调：输出带文件版本戳的公共样式。
 */
function wkr_head_common_styles(): void {
	echo '<link rel="stylesheet" href="' . wkr_asset( '/assets/css/bulma.min.css' ) . '">' . PHP_EOL;
	echo '<link rel="stylesheet" href="' . wkr_asset( '/assets/fontawesome/7.3.1/css/all.min.css' ) . '">' . PHP_EOL;
}

/**
 * wkr_head 默认回调：内联输出压缩后的 [v-cloak] 骨架屏样式。
 * 随页面首批 HTML 到达，避免 Vue 挂载前闪现未编译的模板文字。
 */
function wkr_head_inline_styles(): void {
	$css = (string) file_get_contents( WKR_ROOT . '/assets/css/inline.min.css' );
	echo '<style id="wkr-inline-css">' . $css . '</style>' . PHP_EOL;
}

/**
 * wkr_head 默认回调：按页面按需挂载各自的样式与脚本。
 *
 * 面板、设置页与前端主题各用一份清单，全部走 wkr_asset() 统一补根网址与 CDN 改写。
 * 脚本统一 defer：不阻塞 HTML 解析，且晚于 body 内联的 dashboard_data / settings_data 执行。
 *
 * @param array<string, mixed> $view 当前模板变量
 */
function wkr_head_page_assets( array $view = array() ): void {
	$routeType = (string) ( $view['route']['type'] ?? '' );
	$theme     = (string) ( $view['theme'] ?? Theme::getName() );

	if ( $routeType === 'admin' ) {
		$styles  = array( '/dashboard/dashboard.css' );
		$scripts = array(
			'/assets/lib/vue.global.prod.js',
			'/assets/wkr.js',
			'/assets/filter.js',
			'/assets/post-form.js',
			'/dashboard/dashboard.js',
		);
	} elseif ( $routeType === 'settings' ) {
		$styles  = array( '/settings/settings.css' );
		$scripts = array(
			'/assets/lib/vue.global.prod.js',
			'/assets/wkr.js',
			'/settings/settings.js',
		);
	} else {
		$styles  = array( '/themes/' . $theme . '/style.css' );
		$scripts = array();
	}

	foreach ( $styles as $stylePath ) {
		echo '<link rel="stylesheet" href="' . wkr_asset( $stylePath ) . '">' . PHP_EOL;
	}

	foreach ( $scripts as $scriptPath ) {
		echo '<script defer src="' . wkr_asset( $scriptPath ) . '"></script>' . PHP_EOL;
	}
}
