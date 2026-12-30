<?php
declare( strict_types=1 );

use App\Application;
use App\Auth\Auth;
use App\Auth\Token;
use App\Cache\Backend\CacheBackendFactory;
use App\Cache\Invalidator;
use App\Cache\QueryCache;
use App\Config;
use App\DB\Database;
use App\Frontend\ContentResolver;
use App\Frontend\PageRouter;
use App\Frontend\Permalink;
use App\Frontend\Theme;
use App\Http\Cookie;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Schema\ContentSchema;

/**
 * 前端路由集成测试：SQLite 内存库 + 真实数据访问封装，页面模板只输出可断言的变量值。
 */

/**
 * 建一个只在本次用例中存在的主题目录；回调结束后即使异常中断也会清理。
 *
 * @param string $name 主题目录名
 * @param string $config config.php 内容
 * @param array<string, string> $templates pages 下文件名到内容的映射
 * @return string 主题根目录
 */
function tempTheme( string $name, string $config, array $templates = array() ): string {
	$root  = dirname( __DIR__ ) . '/themes/' . $name;
	$pages = $root . '/pages';

	mkdir( $pages, 0777, true );
	file_put_contents( $root . '/config.php', $config );

	foreach ( $templates as $file => $content ) {
		file_put_contents( $pages . '/' . $file, $content );
	}

	register_shutdown_function(
		static function () use ( $root ): void {
			if ( ! is_dir( $root ) ) {
				return;
			}
			foreach ( scandir( $root ) as $entry ) {
				if ( $entry === '.' || $entry === '..' ) {
					continue;
				}
				$path = $root . '/' . $entry;

				if ( is_dir( $path ) ) {
					foreach ( scandir( $path ) as $child ) {
						if ( $child === '.' || $child === '..' ) {
							continue;
						}
						$file = $path . '/' . $child;

						if ( is_file( $file ) ) {
							unlink( $file );
						}
					}
					rmdir( $path );
					continue;
				}

				unlink( $path );
			}
			rmdir( $root );
		}
	);

	return $root;
}
function frontendRequest( string $uri, string $theme, array $query = array() ): Request {
	$_SERVER['REQUEST_URI']    = $uri;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['WKR_THEME']      = $theme;
	$_GET                      = $query;

	return Request::fromGlobals();
}

/**
 * 给面板用例注入管理员身份：角色从内存 usermeta 读取，令牌走 httpOnly cookie 路径。
 * 身份留在 Auth 的请求级缓存里，cookie 即刻清除，不污染后续用例。
 *
 * @return void 无返回值
 */
function dashboardAdminIdentity(): void {
	$values = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );

	$database = new Database( $config );
	$medoo    = $GLOBALS['wpdb']->medoo();
	$medoo->exec( 'CREATE TABLE IF NOT EXISTS wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->insert(
		'usermeta',
		array(
			'user_id'    => 7,
			'meta_key'   => 'wp_capabilities',
			'meta_value' => serialize( array( 'administrator' => true ) ),
		)
	);

	$_COOKIE[ Cookie::TOKEN_NAME ] = Token::signToken( 7 );
	unset( $_SERVER['HTTP_AUTHORIZATION'] );
	Auth::resolveUser( frontendRequest( PageRouter::ADMIN_PATH, 'default' ), $database );
	unset( $_COOKIE[ Cookie::TOKEN_NAME ] );
}

/**
 * 分发出一个前端响应；options 可补 query、建表 sql 与额外夹具行（表名 => 行列表）。
 *
 * @param string $uri 请求路径
 * @param string $theme 主题名
 * @param array<string, mixed> $options query 查询串、sql 建表语句与 rows 额外夹具行
 * @return Response 前端响应
 */
function frontendResponse( string $uri, string $theme = 'default', array $options = array() ): Response {
	wkr_locale_reset();
	$wpdb = postsQueryFixture();
	$wpdb->insert(
		'posts',
		array(
			'ID'          => 95,
			'post_title'  => 'Radio 95',
			'post_name'   => 'radio-95',
			'post_type'   => 'radio',
			'post_status' => 'publish',
		)
	);
	$wpdb->insert(
		'wnd_analyses',
		array(
			'post_id'     => 95,
			'total_views' => 1000,
		)
	);
	$wpdb->insert(
		'term_relationships',
		array(
			'object_id'        => 95,
			'term_taxonomy_id' => 100,
		)
	);
	$wpdb->insert(
		'posts',
		array(
			'ID'          => 96,
			'post_title'  => 'Numeric Slug',
			'post_name'   => '2026',
			'post_type'   => 'page',
			'post_status' => 'publish',
		)
	);

	foreach ( $options['sql'] ?? array() as $statement ) {
		$wpdb->medoo()->exec( $statement );
	}

	foreach ( $options['rows'] ?? array() as $table => $rows ) {
		foreach ( $rows as $row ) {
			$wpdb->insert( (string) $table, $row );
		}
	}

	if ( PageRouter::isSettingsPath( $uri ) ) {
		$wpdb->medoo()->exec( 'CREATE TABLE IF NOT EXISTS wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );
	}

	if ( PageRouter::isAdminPath( $uri ) || PageRouter::isSettingsPath( $uri ) ) {
		dashboardAdminIdentity();
	}

	$request = frontendRequest( $uri, $theme, $options['query'] ?? array() );

	return ( new PageRouter() )->dispatch( $request );
}

/**
 * 输出响应正文，默认剥掉 debug 折叠区以免干扰页面断言。
 *
 * @param Response $response 前端响应
 * @param bool $stripDebug 是否剥离 debug 折叠区
 * @return string 页面正文
 */
function responseBody( Response $response, bool $stripDebug = true ): string {
	// 测试运行器已输出文本，send() 里的 header 调用会告警；仅在此屏蔽。
	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = ob_get_clean();
	error_reporting( $level );

	if ( $stripDebug ) {
		$body = preg_replace( '#<details>.*?</details>#s', '', (string) $body );
	}

	return (string) $body;
}

function frontendBody( string $uri, string $theme = 'default', bool $stripDebug = true, array $query = array(), array $rows = array() ): string {
	return responseBody( frontendResponse( $uri, $theme, array( 'query' => $query, 'rows' => $rows ) ), $stripDebug );
}

/**
 * 给前端请求注入指定角色的登录身份，角色从独立内存库写入；
 * 用鉴权令牌解析后清掉请求头，身份留在 Auth 请求级缓存供后续 current_user_can 使用。
 * 用例结束后需自行 Auth::clearCurrentUser() 清理。
 *
 * @param array<int, string> $roles 角色名列表
 * @return void 无返回值
 */
function frontendIdentity( array $roles ): void {
	$fixture = permissionFunctionFixture( $roles );
	resolvePermissionIdentity( $fixture[1] );
}

test( '首页命中当前主题模板并输出最新文章，条数按主题配置', function (): void {
	$home = frontendBody( '/' );

	assertTrue( str_contains( $home, 'default · 首页' ) );

	// 首页类型由主题配置决定，断言只覆盖当前配置的类型，避免受主题调整影响。
	$fixtureIds = array(
		'post'  => array( 5, 2, 1 ),
		'radio' => array( 95 ),
	);

	foreach ( ContentSchema::getHomePostTypes() as $type ) {
		foreach ( $fixtureIds[ $type ] ?? array() as $id ) {
			assertTrue( str_contains( $home, 'href="/' . $type . '/' . $id . '"' ) );
		}
	}

	assertFalse( str_contains( $home, 'Draft Alpha' ) );
} );

test( 'taxonomy/slug 命中分类列表，term 与文章由封装查出', function (): void {
	$body = frontendBody( '/category/news' );

	assertTrue( str_contains( $body, 'default · 分类列表' ) );
	assertTrue( str_contains( $body, 'taxonomy: category' ) );
	assertTrue( str_contains( $body, 'slug: news' ) );
	assertTrue( str_contains( $body, 'term: News' ) );
	assertTrue( str_contains( $body, 'Alpha' ) );
	assertFalse( str_contains( $body, 'Draft Alpha' ) );
	assertTrue( str_contains( frontendBody( '/category/missing' ), 'default · 404' ) );
} );

test( '归档按 taxonomy 关联的 post_type 查询，未关联的类型不出现', function (): void {
	$archive = frontendBody( '/category/news' );

	assertTrue( str_contains( $archive, 'Alpha' ) );
	// category 只关联 post，挂了 category term 的 radio 文章不应出现在归档里。
	assertFalse( str_contains( $archive, 'Radio 95' ) );
	assertFalse( str_contains( $archive, 'href="/radio/95"' ) );

	// post_tag 只关联 post，挂在 page 上的同一个 term 不应出现在归档里。
	$tag = frontendBody( '/post_tag/php' );

	assertFalse( str_contains( $tag, 'Gamma' ) );
	assertTrue( str_contains( frontendBody( '/gamma' ), 'href="/post_tag/php"' ) );
} );

test( '分类列表项链接到详情，条数按主题配置', function (): void {
	$default = frontendBody( '/category/featured' );

	assertTrue( str_contains( $default, 'href="/post/1"' ) );
	assertTrue( str_contains( $default, 'href="/post/2"' ) );
} );

test( '详情页输出所属分类链接，只输出主题声明的分类法', function (): void {
	$body = frontendBody( '/post/1' );

	assertTrue( str_contains( $body, 'href="/category/news"' ) );
	assertTrue( str_contains( $body, 'href="/category/featured"' ) );
	assertTrue( str_contains( frontendBody( '/gamma' ), 'href="/post_tag/php"' ) );
} );

test( '模板函数按主题声明生成详情与分类链接', function (): void {
	$_SERVER['WKR_THEME'] = 'default';

	assertSame( '/post/7', wkr_get_permalink( array( 'post_type' => 'post', 'ID' => 7 ) ) );
	assertSame( '/about%20us', wkr_get_permalink( array( 'post_type' => 'page', 'post_name' => 'about us' ) ) );
	assertSame( '/2026', wkr_get_permalink( array( 'post_type' => 'page', 'post_name' => '2026' ) ) );
	assertSame( '', wkr_get_permalink( array( 'post_type' => 'unknown', 'ID' => 7 ) ) );
	assertSame( '/category/news', wkr_get_term_link( array( 'taxonomy' => 'category', 'slug' => 'news' ) ) );
	assertSame( '', wkr_get_term_link( array( 'taxonomy' => 'topic', 'slug' => 'news' ) ) );
} );

test( 'post 编辑深链用 GET 参数且带面板绝对路径', function (): void {
	assertSame( '/dashboard?module=post/post-form&post_id=12', wkr_get_post_edit_url( 12 ) );
} );

test( 'meta 值列表可展示标量、多值与数组', function (): void {
	assertSame( 'blue', wkr_meta_value( array( 'blue' ) ) );
	assertSame( 'blue, red', wkr_meta_value( array( 'blue', 'red' ) ) );
	assertSame( '{"a":1}', wkr_meta_value( array( array( 'a' => 1 ) ) ) );
	assertSame( '', wkr_meta_value( array() ) );
} );

test( 'id 类型只接受 id，草稿与 post_name 形式按 404', function (): void {
	$byId = frontendBody( '/post/1' );

	assertTrue( str_contains( $byId, 'default · 内容详情' ) );
	assertTrue( str_contains( $byId, 'id: 1' ) );
	assertTrue( str_contains( $byId, 'title: Alpha' ) );
	assertTrue( str_contains( frontendBody( '/post/alpha' ), 'default · 404' ) );
	assertTrue( str_contains( frontendBody( '/post/4' ), 'default · 404' ) );
} );

test( '根目录页面按 post_name 命中，数字 slug 也可访问', function (): void {
	$byName = frontendBody( '/gamma' );

	assertTrue( str_contains( $byName, 'default · 内容详情' ) );
	assertTrue( str_contains( $byName, 'post_type: page' ) );
	assertTrue( str_contains( $byName, 'slug: gamma' ) );
	assertTrue( str_contains( $byName, 'title: Gamma' ) );

	$numeric = frontendBody( '/2026' );

	assertTrue( str_contains( $numeric, 'default · 内容详情' ) );
	assertTrue( str_contains( $numeric, 'slug: 2026' ) );
	assertTrue( str_contains( $numeric, 'title: Numeric Slug' ) );

	assertTrue( str_contains( frontendBody( '/3' ), 'default · 404' ) );
	assertTrue( str_contains( frontendBody( '/missing' ), 'default · 404' ) );
	assertTrue( str_contains( frontendBody( '/page/gamma' ), 'default · 404' ) );
} );

test( '详情页输出全量 meta，白名单由 API 出口负责', function (): void {
	$body = frontendBody( '/post/1' );

	assertTrue( str_contains( $body, 'color: blue' ) );
	assertTrue( str_contains( $body, 'price: 10' ) );
} );

test( '首页与归档列表展示每篇文章的全量 meta 与 terms', function (): void {
	// 首页取 radio 类型，额外给它补一条 color meta 再断言两种展示。
	$rows = array(
		'postmeta' => array(
			array( 'meta_id' => 900, 'post_id' => 95, 'meta_key' => 'color', 'meta_value' => 'green' ),
		),
	);
	$home = responseBody( frontendResponse( '/', 'default', array( 'rows' => $rows ) ) );

	assertTrue( str_contains( $home, '<a class="tag is-link is-light" href="/category/news">News</a>' ) );
	assertTrue( str_contains( $home, '<span class="tag is-info is-light">color=green</span>' ) );

	$archive = frontendBody( '/category/news' );

	assertTrue( str_contains( $archive, '<a class="tag is-link is-light" href="/category/news">News</a>' ) );
	assertTrue( str_contains( $archive, '<a class="tag is-link is-light" href="/category/featured">Featured</a>' ) );
	assertTrue( str_contains( $archive, '<span class="tag is-info is-light">color=blue</span>' ) );
	assertTrue( str_contains( $archive, '<span class="tag is-info is-light">price=10</span>' ), '前端模板展示全量 meta，白名单由 API 出口负责' );
} );

test( '首页与归档列表展示缩略图与浏览量，缺缩略图回退占位', function (): void {
	$attachTable = 'CREATE TABLE wp_wnd_attachments ( ID INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER, file_path TEXT, mime_type TEXT, meta_key TEXT, created_at INTEGER )';
	$optionTable = 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )';
	// 首页只显示 radio 95，归档 /category/news 含 post 1：两者都挂缩略图，post 2 无缩略图回退占位。
	$rows = array(
		'wnd_attachments' => array(
			array( 'ID' => 61, 'post_id' => 95, 'file_path' => '2026/12/20/home-cover.png', 'mime_type' => 'image/png' ),
			array( 'ID' => 62, 'post_id' => 1, 'file_path' => '2026/12/20/archive-cover.png', 'mime_type' => 'image/png' ),
		),
		'postmeta' => array(
			array( 'post_id' => 95, 'meta_key' => 'wnd_meta', 'meta_value' => serialize( array( '_thumbnail_id' => 61 ) ) ),
			array( 'post_id' => 1, 'meta_key' => 'wnd_meta', 'meta_value' => serialize( array( '_thumbnail_id' => 62 ) ) ),
		),
	);

	$home = responseBody( frontendResponse( '/', 'default', array( 'sql' => array( $optionTable, $attachTable ), 'rows' => $rows ) ) );
	assertTrue( str_contains( $home, 'src="/2026/12/20/home-cover.png"' ), '首页展示 radio 95 缩略图 URL' );
	assertTrue( str_contains( $home, 'class="fas fa-eye mr-1"' ), '首页展示浏览量图标' );
	assertTrue( str_contains( $home, '>1000</span>' ), '首页展示 radio 95 浏览量 1000' );

	$archive = responseBody( frontendResponse( '/category/news', 'default', array( 'sql' => array( $optionTable, $attachTable ), 'rows' => $rows ) ) );
	assertTrue( str_contains( $archive, 'src="/2026/12/20/archive-cover.png"' ), '归档展示 post 1 缩略图 URL' );
	assertTrue( str_contains( $archive, 'class="fas fa-eye mr-1"' ), '归档展示浏览量图标' );
	assertTrue( str_contains( $archive, '>10</span>' ), '归档展示 post 1 浏览量 10' );

	// 无缩略图的行回退占位：不带 wnd_meta 的归档列表。
	$plain = responseBody( frontendResponse( '/category/news', 'default' ) );
	assertTrue( str_contains( $plain, 'class="fas fa-image"' ), '无缩略图的行回退占位图标' );
} );

test( '详情页形态按 post_type 声明匹配', function (): void {
	assertTrue( str_contains( frontendBody( '/post/1' ), 'default · 内容详情' ) );
	assertTrue( str_contains( frontendBody( '/post/alpha' ), 'default · 404' ) );
	assertTrue( str_contains( frontendBody( '/gamma' ), 'default · 内容详情' ) );
	assertTrue( str_contains( frontendBody( '/3' ), 'default · 404' ) );
	assertTrue( str_contains( frontendBody( '/radio/95' ), 'title: Radio 95' ) );
	assertTrue( str_contains( frontendBody( '/radio/live' ), 'default · 404' ) );
} );

test( 'URL 第一段可映射，旧段名不再命中详情', function (): void {
	$theme    = 'map_test';
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		tempTheme(
			$theme,
			"<?php\nreturn [ 'post_types' => [ 'post' => [ 'url_identifier' => 'id', 'url_prefix' => 'archives' ], 'page' => [ 'url_identifier' => 'post_name', 'url_prefix' => '' ] ] ];\n",
			array( 'single.php' => "<?php echo 'MAP ' . \$view['post_type'] . ' ' . ( \$view['id'] ?? '-' ) . ' ' . ( \$view['slug'] ?? '-' );" )
		);
		$_SERVER['WKR_THEME'] = $theme;

		assertSame( '/archives/7', wkr_get_permalink( array( 'post_type' => 'post', 'ID' => 7 ) ) );
		assertSame( '/about', wkr_get_permalink( array( 'post_type' => 'page', 'post_name' => 'about' ) ) );
		assertSame( 'post', Permalink::typeForSegment( 'archives' ) );
		assertSame( array( 'page' ), Permalink::rootPostTypes() );
		assertTrue( str_contains( frontendBody( '/archives/1', $theme ), 'MAP post 1 -' ) );
		assertTrue( str_contains( frontendBody( '/gamma', $theme ), 'MAP page - gamma' ) );
		assertSame( '<h1>404</h1>', frontendBody( '/post/1', $theme ) );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( 'preview 查看非公开内容：匿名不可见，作者本人与管理员可见', function (): void {
	// 未登录：即使带 preview 也看不了 draft（ID=4，作者 3）。
	Auth::clearCurrentUser();
	assertTrue( str_contains( frontendBody( '/post/4', 'default', true, array( 'preview' => 'true' ) ), 'default · 404' ) );
	assertTrue( str_contains( frontendBody( '/post/4' ), 'default · 404' ) );

	// 作者本人（user 7）预自己的 draft：注入一个作者 7 的 draft，preview 可见、不带参数不可见。
	frontendIdentity( array( 'author' ) );
	try {
		$rows = array(
			'posts' => array(
				array( 'ID' => 300, 'post_title' => 'Own Draft', 'post_author' => 7, 'post_name' => 'own-draft', 'post_type' => 'post', 'post_status' => 'draft' ),
			),
		);
		$body = frontendBody( '/post/300', 'default', true, array( 'preview' => 'true' ), $rows );
		assertTrue( str_contains( $body, 'title: Own Draft' ) );
		assertTrue( str_contains( frontendBody( '/post/300', 'default', true, array(), $rows ), 'default · 404' ) );

		// 他人 draft（作者 3）即使是作者角色也不可预览。
		assertTrue( str_contains( frontendBody( '/post/4', 'default', true, array( 'preview' => 'true' ), $rows ), 'default · 404' ) );
	} finally {
		Auth::clearCurrentUser();
	}

	// 管理员（editor 持 manage_others）可预览任意作者的 draft。
	frontendIdentity( array( 'editor' ) );
	try {
		$body = frontendBody( '/post/4', 'default', true, array( 'preview' => 'true' ) );
		assertTrue( str_contains( $body, 'title: Draft Alpha' ) );
	} finally {
		Auth::clearCurrentUser();
	}
} );

test( 'preview 用原文类型段 + revision ID 查看待审副本', function (): void {
	frontendIdentity( array( 'editor' ) );
	try {
		// 原文 post 1 是 publish，副本 ID 用原文类型段 /post/301 定位。
		$rows = array(
			'posts' => array(
				array( 'ID' => 301, 'post_title' => 'Pending Revision', 'post_author' => 2, 'post_name' => 'pending-revision', 'post_type' => 'revision', 'post_status' => 'pending', 'post_parent' => 1 ),
			),
		);
		$body = frontendBody( '/post/301', 'default', true, array( 'preview' => 'true' ), $rows );
		assertTrue( str_contains( $body, 'title: Pending Revision' ) );
		assertTrue( str_contains( frontendBody( '/post/301', 'default', true, array(), $rows ), 'default · 404' ) );
	} finally {
		Auth::clearCurrentUser();
	}
} );

test( '未匹配路径走主题 404 模板', function (): void {
	assertTrue( str_contains( frontendBody( '/unknown/thing' ), 'default · 404' ) );
	assertTrue( str_contains( frontendBody( '/post/1/2' ), 'default · 404' ) );
} );

test( '前台译文直接写入 HTML 源码，复数按数量选择形式', function (): void {
	$zh = frontendBody( '/' );

	assertTrue( str_contains( $zh, 'default · 首页' ) );
	assertTrue( str_contains( $zh, 'common header' ) === false );
	assertTrue( str_contains( $zh, '公共头部' ) );

	$en = frontendBody( '/', 'default', true, array( 'lang' => 'en_US' ) );

	assertTrue( str_contains( $en, 'default · Home' ) );
	assertTrue( str_contains( $en, 'Common header' ) );
	assertTrue( str_contains( $en, '公共头部' ) === false );
} );

test( '管理面板统一走根目录入口，不随主题变化', function (): void {
	$index   = frontendBody( PageRouter::ADMIN_PATH );
	$subpage = frontendBody( PageRouter::ADMIN_PATH . '/anything' );

	assertTrue( str_contains( $index, '<title>管理面板</title>' ) );
	assertTrue( str_contains( $index, 'topbar-title">' . __( 'Dashboard', 'wkr' ) . '</h1>' ) );
	assertTrue( str_contains( $index, '"path":"' . PageRouter::ADMIN_PATH . '"' ) );
	assertTrue( str_contains( $subpage, '"path":"' . PageRouter::ADMIN_PATH . '/anything"' ) );
} );

test( '管理面板外壳引入 Bulma 与前端架构资源', function (): void {
	$body = frontendBody( PageRouter::ADMIN_PATH );

	// 本地静态资源。
	assertTrue( str_contains( $body, '/assets/css/bulma.min.css' ) );
	assertTrue( str_contains( $body, '/assets/fontawesome/7.3.1/css/all.min.css' ) );
	assertTrue( str_contains( $body, 'vue.global.prod.js' ) );
	assertTrue( str_contains( $body, PageRouter::ADMIN_PATH . '/dashboard.css' ) );
	assertTrue( str_contains( $body, '/assets/wkr.js' ) );
	assertTrue( str_contains( $body, PageRouter::ADMIN_PATH . '/dashboard.js' ) );

	// 面板全局参数（历史布局契约）。
	// 单一 dashboard_data 对象（对齐插件）。
	assertTrue( str_contains( $body, 'const dashboard_data = ' ) );
	assertTrue( str_contains( $body, '"base":"' . PageRouter::ADMIN_PATH . '"' ) );
	assertTrue( str_contains( $body, '"menus":[' ) );
	assertTrue( str_contains( $body, '"loggedIn":' ) );
	assertTrue( str_contains( $body, '"locale":"' ) );
	assertTrue( str_contains( $body, '"locales":[' ) );
	assertTrue( str_contains( $body, '"route":{' ) );
	// GET ?module 深链入口（A2/A4）字段。
	assertTrue( str_contains( $body, '"module":"' ) );
	assertTrue( str_contains( $body, '"query":' ) );

	// 侧栏 / 内容区骨架与图标。
	assertTrue( str_contains( $body, 'ref="moduleHost"' ) );
	// 加载遮罩与高度过渡挂载区（覆盖式，不插入文字行撑落布局）。
	assertTrue( str_contains( $body, 'class="module-area" :class="{ \'is-loading\': loading }"' ) );
	assertTrue( str_contains( $body, 'class="module-loading"' ) );
	// 裁切留白容器：负 margin + padding 扩出阴影空间（见 dashboard.css 注释）。
	assertTrue( str_contains( $body, 'class="module-host"' ) );
	assertTrue( str_contains( $body, 'fa-solid fa-bars' ) );
	assertTrue( str_contains( $body, '"icon":"gauge-high"' ) );
	assertTrue( str_contains( $body, '"label":"概览"' ) );

	// 语言切换 / 退出。
	assertTrue( str_contains( $body, 'language-switch' ) );
	assertTrue( str_contains( $body, 'fa-right-from-bracket' ) );
	assertTrue( str_contains( $body, 'aria-label="退出"' ) );
} );

test( '系统设置页独立渲染，GET group 切换对应表单', function (): void {
	$general = frontendBody( PageRouter::SETTINGS_PATH );
	$email   = frontendBody( PageRouter::SETTINGS_PATH, 'default', true, array( 'group' => 'email' ) );

	assertTrue( str_contains( $general, '<title>系统设置</title>' ) );
	assertTrue( str_contains( $general, '>常规</a>' ) );
	assertTrue( str_contains( $general, '>密钥</a>' ) );
	assertTrue( str_contains( $general, '>订单</a>' ) );
	assertTrue( str_contains( $general, '>邮件</a>' ) );
	assertTrue( str_contains( $general, 'href="/settings?group=general"' ) );
	assertTrue( str_contains( $general, 'href="/settings?group=accesskey"' ) );
	assertTrue( str_contains( $general, 'href="/settings?group=sms"' ) );
	assertTrue( str_contains( $general, 'href="/settings?group=oss"' ) );
	assertTrue( str_contains( $general, 'href="/settings?group=optimize"' ) );
	assertTrue( str_contains( $general, '"name":"front_page"' ) );
	assertFalse( str_contains( $general, '"name":"aliyun_dm_account"' ) );
	assertTrue( str_contains( $general, '"action":"admin/update-config"' ) );
	assertTrue( str_contains( $general, '"payload_root":"config"' ) );
	assertTrue( str_contains( $email, '"name":"aliyun_dm_account"' ) );
	assertFalse( str_contains( $email, '"name":"front_page"' ) );
	assertTrue( str_contains( $email, '"group":"email","savedText":"已保存","locale":"zh_CN"' ) );
	assertTrue( str_contains( $email, 'id="settings-locale"' ) );
	assertTrue( str_contains( $email, 'id="settings-logout"' ) );
	assertTrue( str_contains( $email, 'fa-right-from-bracket' ) );
	assertTrue( str_contains( $email, 'aria-label="退出"' ) );
	assertTrue( str_contains( $email, 'vue.global.prod.js' ) );
	assertTrue( str_contains( $email, '/assets/wkr.js' ) );
	assertTrue( str_contains( $email, PageRouter::SETTINGS_PATH . '/settings.js' ) );
	assertFalse( str_contains( $email, '/forms/email/script.js' ) );
	assertFalse( str_contains( $email, '/forms/email/view.php' ) );

	$english = frontendBody( PageRouter::SETTINGS_PATH, 'default', true, array( 'lang' => 'en_US' ) );
	assertTrue( str_contains( $english, '<html lang="en_US">' ) );
	assertTrue( str_contains( $english, '>General</a>' ) );
	assertTrue( str_contains( $english, '>API Keys</a>' ) );
	assertTrue( str_contains( $english, '>Mail</a>' ) );
	assertTrue( str_contains( $english, '"label":"前端页面"' ) );
	assertFalse( str_contains( $english, '常规' ) );
} );

test( '系统设置未知分组回落首个表单，页面不经主题外壳', function (): void {
	$body = frontendBody( PageRouter::SETTINGS_PATH, 'default', true, array( 'group' => 'unknown' ) );

	assertTrue( str_contains( $body, '"name":"front_page"' ) );
	assertFalse( str_contains( $body, 'default · 公共页脚' ) );
} );

test( '系统设置仅管理员可访问', function (): void {
	$values                = fixtureConfig();
	$values['db']['type']  = 'sqlite';
	$values['db']['database'] = ':memory:';
	$config                = Config::fromArray( $values );

	Token::configure( $config );
	Auth::configure( $config );

	$database = new Database( $config );
	$GLOBALS['wpdb'] = $database->wpdb();
	$database->connection()->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );

	$response = ( new PageRouter() )->dispatch( frontendRequest( PageRouter::SETTINGS_PATH, 'default' ) );

	assertSame( 403, $response->getStatus() );
} );

test( '语言来源按 GET、cookie、浏览器头、默认值依次解析', function (): void {
	$get       = $_GET;
	$cookie    = $_COOKIE;
	$header    = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null;
	$queryLang = static fn ( string $lang ): string => frontendBody( PageRouter::ADMIN_PATH, 'default', true, array( 'lang' => $lang ) );

	try {
		$_GET                            = array( 'lang' => 'en' );
		$_COOKIE['wkr_lang']             = 'zh_CN';
		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'zh-CN,zh;q=0.9';

		assertTrue( str_contains( $queryLang( 'en' ), '<html lang="en_US">' ) );
		assertTrue( str_contains( $queryLang( 'zh_TW' ), '<html lang="zh_CN">' ) );

		$_GET = array();

		assertTrue( str_contains( frontendBody( PageRouter::ADMIN_PATH ), '<html lang="zh_CN">' ) );

		$_COOKIE['wkr_lang'] = 'en_US';

		assertTrue( str_contains( frontendBody( PageRouter::ADMIN_PATH ), '<html lang="en_US">' ) );

		unset( $_COOKIE['wkr_lang'] );
		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'en-US,en;q=0.9';

		assertTrue( str_contains( frontendBody( PageRouter::ADMIN_PATH ), '<html lang="en_US">' ) );

		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'fr-FR,fr;q=0.9';

		assertTrue( str_contains( frontendBody( PageRouter::ADMIN_PATH ), '<html lang="zh_CN">' ) );
	} finally {
		$_GET    = $get;
		$_COOKIE = $cookie;

		if ( $header === null ) {
			unset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] );
		} else {
			$_SERVER['HTTP_ACCEPT_LANGUAGE'] = $header;
		}
	}
} );

test( '翻译函数按域读取英文原文词表，复数与回落符合 WP 语义', function (): void {
	assertTrue( __( 'Dashboard', 'wkr' ) === '管理面板' );
	assertTrue( __( 'Home', 'default' ) === '首页' );
	assertTrue( __( 'Unlisted text', 'wkr' ) === 'Unlisted text' );
	assertTrue( __( 'Unlisted text', 'missing' ) === 'Unlisted text' );
	assertTrue( esc_html__( '<img>', 'wkr' ) === '&lt;img&gt;' );
	assertTrue( wkr_strings( 'missing' ) === array() );
	assertTrue( _n( 'SQL {n} query', 'SQL {n} queries', 1, 'default' ) === 'SQL {n} 条' );
	assertTrue( is_file( dirname( __DIR__ ) . '/languages/zh_CN.php' ) );
	assertTrue( is_file( dirname( __DIR__ ) . '/themes/default/languages/zh_CN.php' ) );
	assertFalse( is_file( dirname( __DIR__ ) . '/languages/en_US.php' ) );
	assertFalse( is_file( dirname( __DIR__ ) . '/themes/default/languages/en_US.php' ) );

	$locale = static fn (): string => 'en_US';

	add_filter( 'wkr_locale', $locale );
	wkr_locale_reset();

	try {
		assertTrue( __( 'Dashboard', 'wkr' ) === 'Dashboard' );
		assertTrue( __( 'Home', 'default' ) === 'Home' );
		assertTrue( _n( 'SQL {n} query', 'SQL {n} queries', 1, 'default' ) === 'SQL {n} query' );
		assertTrue( _n( 'SQL {n} query', 'SQL {n} queries', 3, 'default' ) === 'SQL {n} queries' );
	} finally {
		remove_filter( 'wkr_locale', $locale );
		wkr_locale_reset();
	}
} );

test( '管理面板语言由 filter 切换并进入词条与页面语言', function (): void {
	$locale = static fn (): string => 'en_US';

	add_filter( 'wkr_locale', $locale );

	try {
		$body = frontendBody( PageRouter::ADMIN_PATH );

		assertTrue( str_contains( $body, '<html lang="en_US">' ) );
		assertTrue( str_contains( $body, '<title>Dashboard</title>' ) );
		// 菜单字段沿用历史外壳：id / label / group / icon / role。
		assertTrue( str_contains( $body, '"label":"Overview"' ) );
		assertTrue( str_contains( $body, 'topbar-title">Dashboard</h1>' ) );
		assertTrue( str_contains( $body, '控制台' ) === false );
	} finally {
		remove_filter( 'wkr_locale', $locale );
		wkr_locale_reset();
	}
} );

test( '入口分流：admin 恒定走前端，api_only 其余路径走 API', function (): void {
	assertFalse( Application::isApiPath( PageRouter::ADMIN_PATH, false ) );
	assertFalse( Application::isApiPath( PageRouter::ADMIN_PATH . '/settings', true ) );
	assertFalse( Application::isApiPath( PageRouter::SETTINGS_PATH, true ) );
	assertFalse( Application::isApiPath( PageRouter::SETTINGS_PATH . '/forms/general.php', true ) );
	assertFalse( Application::isApiPath( '/', false ) );
	assertFalse( Application::isApiPath( '/category/news', false ) );
	assertTrue( Application::isApiPath( '/api/query/posts', false ) );
	assertTrue( Application::isApiPath( '/api', false ) );
	assertTrue( Application::isApiPath( '/query/posts', true ) );
	assertTrue( Application::isApiPath( '/', true ) );
} );

test( 'default 主题公共头部与页脚覆盖前端页面，不进入管理面板', function (): void {
	assertTrue( str_contains( frontendBody( '/' ), 'default · 公共头部' ) );
	assertTrue( str_contains( frontendBody( '/post/1' ), 'default · 公共页脚' ) );
	assertTrue( str_contains( frontendBody( '/category/missing' ), 'default · 公共页脚' ) );
	assertFalse( str_contains( frontendBody( PageRouter::ADMIN_PATH ), 'default · 公共页脚' ) );
} );

test( '列表查询保留默认 meta / term 预取', function (): void {
	// 分类列表固定包含带 meta / term 夹具的 post，不受首页类型配置影响。
	frontendBody( '/category/news' );

	$termsFound = false;
	$metaFound  = false;

	$generations = array();
	foreach ( array( 'term_relationships', 'term_taxonomy', 'terms' ) as $table ) {
		$generations[] = \App\Cache\Invalidator::getTableGeneration( $table );
	}
	wp_cache_get( 1, 'wkr_post_terms:' . implode( '.', $generations ), false, $termsFound );
	wp_cache_get( 1, 'wkr_post_meta', false, $metaFound );

	assertTrue( $termsFound );
	assertTrue( $metaFound );
} );

test( '主题页脚输出耗时，debug 时列出 SQL 明细', function (): void {
	$body = frontendBody( '/', 'default', false );

	assertTrue( str_contains( $body, '耗时：' ) );
	assertTrue( str_contains( $body, 'ms</p>' ) );

	$debug = \App\Config::fromFile()->debug;

	if ( $debug ) {
		assertTrue( str_contains( $body, '<details>' ) );
		assertTrue( str_contains( $body, 'ms</td>' ) );
	} else {
		assertFalse( str_contains( $body, '<details>' ) );
	}
} );

test( '非法主题名不加载主题模板', function (): void {
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		assertSame( '<h1>404</h1>', frontendBody( '/', '../evil' ) );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( '主题配置平铺在 config.php 顶层', function (): void {
	$_SERVER['WKR_THEME'] = 'default';
	$config               = ContentSchema::getConfig();

	assertTrue( isset( $config['post_type_url_identifier'] ) );
	assertTrue( is_array( $config['taxonomy_post_types'] ) );
	assertTrue( is_file( \App\Frontend\Theme::getRootPath() . '/config.php' ) );
} );

test( '分页页码从查询串进入查询偏移与模板变量', function (): void {
	$seen    = array();
	$capture = static function ( array $args ) use ( &$seen ): array {
		$seen[] = $args;

		return $args;
	};
	add_filter( 'wkr_posts_pre_query', $capture );

	try {
		$body = frontendBody( '/', 'default', false, array( 'paged' => '2' ) );

		assertTrue( $seen !== array() );
		$perPage = ContentSchema::getHomePerPage();
		assertSame( $perPage, $seen[0]['offset'] ?? null );
		assertSame( $perPage + 1, $seen[0]['posts_per_page'] ?? null );
		assertTrue( str_contains( $body, 'href="/?paged=1"' ) );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '分页链接保留原有查询参数，非法页码回落第一页，超上限抛 400', function (): void {
	$_SERVER['REQUEST_URI'] = '/category/news?foo=bar';

	assertSame( '/category/news?foo=bar&paged=3', wkr_get_paged_url( 3 ) );
	assertSame( '/category/news?foo=bar&amp;paged=2', wkr_paged_url( 2 ) );
	assertSame( '', wkr_get_paged_url( 0 ) );

	$body = frontendBody( '/', 'default', false, array( 'paged' => 'abc' ) );

	assertFalse( str_contains( $body, 'href="/?paged=' ) );

	// 超上限页码抛 HttpException，由 Application 转成 400：不进大 OFFSET 查询，也不为天文页码生成缓存键。
	try {
		frontendResponse( '/', 'default', array( 'query' => array( 'paged' => '999999999999999999999' ) ) );
		fail( '超上限页码应抛出 HttpException' );
	} catch ( HttpException $e ) {
		assertSame( 400, $e->status );
		assertSame( 'invalid_paged', $e->errorCode );
	}
} );

test( 'debug 时 footer 按 SQL 表格排版打印 $view', function (): void {
	$body  = frontendBody( '/post/1', 'default', false );
	$debug = \App\Config::fromFile()->debug;

	if ( $debug ) {
		assertTrue( str_contains( $body, '视图变量' ) );
		assertTrue( str_contains( $body, '<th>变量</th>' ) );
		assertTrue( str_contains( $body, '<code>isAdmin</code>' ) );
		assertTrue( str_contains( $body, '<code>post</code>' ) );
	} else {
		assertFalse( str_contains( $body, '视图变量' ) );
	}
} );

test( 'URL 编码的 slug 能往返命中详情与分类', function (): void {
	$rows = array(
		'posts' => array(
			array(
				'ID'          => 97,
				'post_title'  => 'Space Page',
				'post_name'   => 'about us',
				'post_type'   => 'page',
				'post_status' => 'publish',
			),
			array(
				'ID'          => 99,
				'post_title'  => 'Space News',
				'post_name'   => 'space-news',
				'post_type'   => 'post',
				'post_status' => 'publish',
			),
		),
		'terms' => array(
			array( 'term_id' => 13, 'name' => 'Tech News', 'slug' => 'tech news' ),
		),
		'term_taxonomy' => array(
			array( 'term_taxonomy_id' => 103, 'term_id' => 13, 'taxonomy' => 'category' ),
		),
		'term_relationships' => array(
			array( 'object_id' => 97, 'term_taxonomy_id' => 103 ),
			array( 'object_id' => 99, 'term_taxonomy_id' => 103 ),
		),
		'wnd_analyses' => array(
			array( 'post_id' => 97, 'total_views' => 10 ),
			array( 'post_id' => 99, 'total_views' => 10 ),
		),
	);
	$post = array( 'post_type' => 'page', 'post_name' => 'about us' );
	$term = array( 'taxonomy' => 'category', 'slug' => 'tech news' );

	$_SERVER['WKR_THEME'] = 'default';
	$postUrl              = wkr_get_permalink( $post );
	$termUrl              = wkr_get_term_link( $term );

	assertSame( '/about%20us', $postUrl );
	assertSame( '/category/tech%20news', $termUrl );

	$detail  = responseBody( frontendResponse( $postUrl, 'default', array( 'rows' => $rows ) ) );
	$archive = responseBody( frontendResponse( $termUrl, 'default', array( 'rows' => $rows ) ) );

	assertTrue( str_contains( $detail, 'slug: about us' ) );
	assertTrue( str_contains( $detail, 'title: Space Page' ) );
	assertTrue( str_contains( $archive, 'term: Tech News' ) );
	assertTrue( str_contains( $archive, 'Space News' ) );
} );

test( 'URL 段重复或与 taxonomy 同名时舍弃后声明者', function (): void {
	$theme    = 'conflict_test';
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		tempTheme(
			$theme,
			"<?php\nreturn [ 'post_types' => [ 'post' => [ 'url_identifier' => 'id', 'url_prefix' => 'stories' ], 'radio' => [ 'url_identifier' => 'id', 'url_prefix' => 'stories' ], 'page' => [ 'url_identifier' => 'post_name', 'url_prefix' => '' ], 'product' => [ 'url_identifier' => 'id', 'url_prefix' => 'news' ] ], 'taxonomies' => [ 'news' => [ 'post_types' => [ 'post' ] ] ] ];\n"
		);
		$_SERVER['WKR_THEME'] = $theme;

		assertSame( array( 'post' => 'stories', 'page' => '' ), ContentSchema::getConfig()['post_type_url_prefix'] );
		assertSame( 'post', Permalink::typeForSegment( 'stories' ) );
		assertSame( '', Permalink::typeForSegment( 'news' ) );
		assertSame( '/stories/7', wkr_get_permalink( array( 'post_type' => 'post', 'ID' => 7 ) ) );
		assertSame( '', wkr_get_permalink( array( 'post_type' => 'radio', 'ID' => 7 ) ) );
		assertSame( '', wkr_get_permalink( array( 'post_type' => 'product', 'ID' => 7 ) ) );
		assertSame( array( 'page' ), Permalink::rootPostTypes() );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( '非法路由配置在 debug 下汇总一条警告日志', function (): void {
	$theme         = 'warning_test';
	$previous      = $_SERVER['WKR_THEME'] ?? null;
	$previousDebug = getenv( 'APP_DEBUG' );
	$log           = dirname( __DIR__ ) . '/logs/warning.log';
	$before        = is_file( $log ) ? (string) file_get_contents( $log ) : '';

	putenv( 'APP_DEBUG=true' );
	$_SERVER['WKR_THEME'] = $theme;

	try {
		tempTheme( $theme, "<?php\nreturn [ 'post_types' => 'bad' ];\n" );
		$config = ContentSchema::getConfig();
		$after  = is_file( $log ) ? (string) file_get_contents( $log ) : '';
		$added  = substr( $after, strlen( $before ) );

		assertTrue( str_contains( $added, 'Theme ' . $theme ) );
		assertTrue( str_contains( $added, 'post_types is not an array' ) );
		assertFalse( str_contains( $added, 'no valid post_type declared' ) );
		assertSame( array( 'post' => 'id', 'page' => 'post_name' ), $config['post_type_url_identifier'] );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}

		if ( $previousDebug === false ) {
			putenv( 'APP_DEBUG' );
		} else {
			putenv( 'APP_DEBUG=' . $previousDebug );
		}
	}
} );

test( '页面模板缺失时正文与状态码都是 404', function (): void {
	$theme    = 'notemplate_test';
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		tempTheme( $theme, "<?php\nreturn [];\n" );
		$response = frontendResponse( '/', $theme );

		assertSame( 404, $response->getStatus() );
		assertSame( '<h1>404</h1>', responseBody( $response, false ) );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( '根目录同 slug 多篇文章时按发布日期取最新一篇', function (): void {
	$rows = array(
		'posts' => array(
			array( 'ID' => 97, 'post_title' => 'Old', 'post_name' => 'shared', 'post_type' => 'page', 'post_status' => 'publish', 'post_date' => '2026-01-01 00:00:00' ),
			array( 'ID' => 98, 'post_title' => 'New', 'post_name' => 'shared', 'post_type' => 'page', 'post_status' => 'publish', 'post_date' => '2026-02-01 00:00:00' ),
		),
	);
	$body = responseBody( frontendResponse( '/shared', 'default', array( 'rows' => $rows ) ) );

	assertTrue( str_contains( $body, 'title: New' ) );
	assertFalse( str_contains( $body, 'title: Old' ) );
} );

test( 'default 主题：radio 列表默认按浏览量倒序，显式排序不被覆盖', function (): void {
	// 浏览量与 ID/日期顺序刻意相反：91 日期最早但浏览量最高。
	$rows = array(
		'posts' => array(
			array( 'ID' => 90, 'post_title' => 'Radio Low', 'post_name' => 'radio-low', 'post_type' => 'radio', 'post_status' => 'publish', 'post_date' => '2026-03-01 00:00:00' ),
			array( 'ID' => 91, 'post_title' => 'Radio High', 'post_name' => 'radio-high', 'post_type' => 'radio', 'post_status' => 'publish', 'post_date' => '2026-01-01 00:00:00' ),
		),
		'wnd_analyses' => array(
			array( 'post_id' => 90, 'total_views' => 5 ),
			array( 'post_id' => 91, 'total_views' => 5000 ),
		),
	);

	$body = responseBody( frontendResponse( '/', 'default', array( 'rows' => $rows ) ) );
	$high = strpos( $body, 'Radio High' );
	$low  = strpos( $body, 'Radio Low' );

	assertTrue( $high !== false && $low !== false, '两篇 radio 都应出现在首页' );
	assertTrue( $high < $low, '浏览量高的 radio 应排在前面' );

	// 显式 orderby 时主题不接管：用独立 fixture 只留两篇 radio，按 post_date 升序验证顺序未被改写。
	$wpdb  = postsQueryFixture();
	$wpdb->delete( 'posts', array( 'ID' => 95 ) );
	$wpdb->insert( 'posts', $rows['posts'][0] );
	$wpdb->insert( 'posts', $rows['posts'][1] );
	$wpdb->insert( 'wnd_analyses', $rows['wnd_analyses'][0] );
	$wpdb->insert( 'wnd_analyses', $rows['wnd_analyses'][1] );

	$captured = array();
	$record   = static function ( array $args ) use ( &$captured ): array {
		$captured[] = $args;

		return $args;
	};
	add_filter( 'wkr_posts_pre_query', $record, 5 );

	try {
		$query = new \App\DB\Query\PostsQuery();
		$ordered = $query->query( array( 'post_type' => 'radio', 'orderby' => 'post_date', 'order' => 'ASC' ) );

		assertSame( array( 91, 90 ), array_map( 'intval', array_column( $ordered, 'ID' ) ) );
		assertSame( 'post_date', $captured[0]['orderby'] ?? null, '主题钩子不应覆盖调用方显式指定的 orderby' );
	} finally {
		remove_filter( 'wkr_posts_pre_query', $record, 5 );
	}
} );

test( 'default 主题：radio 查询按浏览量排序时 INNER JOIN 过滤无统计行的文章', function (): void {
	$rows = array(
		'posts' => array(
			array( 'ID' => 92, 'post_title' => 'Radio No Stats', 'post_name' => 'radio-no-stats', 'post_type' => 'radio', 'post_status' => 'publish' ),
		),
	);

	$body = responseBody( frontendResponse( '/', 'default', array( 'rows' => $rows ) ) );
	assertFalse( str_contains( $body, 'Radio No Stats' ), '统计表缺行的文章应被 INNER JOIN 过滤' );
} );

test( '前台归档与首页列表走查询缓存，写入后按代际失效', function (): void {
	$wpdb = postsQueryFixture();
	resetCacheState();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	$sqls = 0;
	$countSql = static function () use ( $wpdb, &$sqls ): void {
		$sqls = $wpdb->medoo()->queryCount();
	};

	try {
		$resolver  = new ContentResolver();
		$term      = array( 'taxonomy' => 'category', 'term_id' => 10 );
		$postTypes = array( 'post' );

		QueryCache::resetStats();
		$countSql();
		$first = $resolver->getPostsForTerm( $term, $postTypes, 10, 1 );
		assertSame( 'miss', QueryCache::meta()['cache'] );
		assertSame( array( 'getMultiple', 'get' ), array_slice( $backend->calls, 0, 2 ), '查询缓存先取代际再读正文' );
		assertContains( 'getMultiple', array_slice( $backend->calls, 2 ), 'meta 预热读持久缓存' );
		assertSame( 'set', $backend->calls[ count( $backend->calls ) - 1 ], '查询缓存未命中后回填正文' );
		assertTrue( $wpdb->medoo()->queryCount() > $sqls, '首次未命中应执行列表查询' );

		QueryCache::resetStats();
		$countSql();
		$backendCallsBeforeHit = $backend->calls;
		$second = $resolver->getPostsForTerm( $term, $postTypes, 10, 1 );
		assertSame( 'hit', QueryCache::meta()['cache'] );
		assertSame( $first, $second );
		assertSame( $sqls, $wpdb->medoo()->queryCount(), '命中缓存不应查库' );
		assertSame( array( 'getMultiple', 'get' ), array_slice( $backend->calls, count( $backendCallsBeforeHit ) ), '命中缓存只取代际与正文，不触发预热' );

		QueryCache::resetStats();
		$countSql();
		$resolver->getPostsForHome( $postTypes, 10, 1 );
		assertSame( 'miss', QueryCache::meta()['cache'], '首页与归档按入口名隔离缓存' );
		assertTrue( $wpdb->medoo()->queryCount() > $sqls, '首页未命中应单独查库' );

		Invalidator::invalidate( 'posts' );
		QueryCache::resetStats();
		$countSql();
		$resolver->getPostsForTerm( $term, $postTypes, 10, 1 );
		assertSame( 'miss', QueryCache::meta()['cache'], '依赖表代际变化后归档缓存失效' );
		assertTrue( $wpdb->medoo()->queryCount() > $sqls, '失效后应重新查库' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'pre_query 按 GET type 的改写进缓存键：不同 type 分键，相同 type 命中', function (): void {
	postsQueryFixture();
	resetCacheState();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	$backupGet = $_GET;
	$scope     = static function ( array $args ): array {
		$type = $_GET['type'] ?? '';
		if ( in_array( $type, array( 'post', 'page' ), true ) ) {
			$args['post_type'] = $type;
		}

		return $args;
	};
	add_filter( 'wkr_posts_pre_query', $scope );

	try {
		$resolver  = new ContentResolver();
		$postTypes = array( 'post', 'page' );

		$_GET = array( 'type' => 'post' );
		QueryCache::resetStats();
		$post = $resolver->getPostsForHome( $postTypes, 10, 1 );
		assertSame( 'miss', QueryCache::meta()['cache'] );

		$_GET = array( 'type' => 'page' );
		QueryCache::resetStats();
		$page = $resolver->getPostsForHome( $postTypes, 10, 1 );
		assertSame( 'miss', QueryCache::meta()['cache'], 'type 改写进键，不同 type 不共用缓存' );
		assertNotSame( $post, $page, '两种 type 的查询结果应不同' );

		$_GET = array( 'type' => 'post' );
		QueryCache::resetStats();
		$postAgain = $resolver->getPostsForHome( $postTypes, 10, 1 );
		assertSame( 'hit', QueryCache::meta()['cache'], '同一 type 再次请求应命中自己的缓存' );
		assertSame( $post, $postAgain );
	} finally {
		$_GET = $backupGet;
		remove_filter( 'wkr_posts_pre_query', $scope );
		CacheBackendFactory::setBackend( null );
	}
} );

test( '列表缓存含 meta/terms/缩略图快照，首页与归档均恒依赖六表', function (): void {
	postsQueryFixture();
	resetCacheState();
	useConfig( cacheFixture() );
	CacheBackendFactory::setBackend( new RecordingCacheBackend() );

	try {
		$resolver  = new ContentResolver();
		$postTypes = array( 'post' );
		$term      = array( 'taxonomy' => 'category', 'term_id' => 10 );
		$tables    = array( 'posts', 'postmeta', 'term_relationships', 'term_taxonomy', 'terms', 'wnd_attachments' );

		// 首页行带 meta / terms / 缩略图快照，六张表任一写入都使缓存失效。
		QueryCache::resetStats();
		$resolver->getPostsForHome( $postTypes, 10, 1 );
		assertSame( 'miss', QueryCache::meta()['cache'] );

		foreach ( $tables as $table ) {
			Invalidator::invalidate( $table );
			QueryCache::resetStats();
			$resolver->getPostsForHome( $postTypes, 10, 1 );
			assertSame( 'miss', QueryCache::meta()['cache'], '首页缓存含快照，' . $table . ' 写入应失效' );
		}

		// 归档同理，即便带 tax_query，依赖也不收窄到 term 三表。
		QueryCache::resetStats();
		$resolver->getPostsForTerm( $term, $postTypes, 10, 1 );
		assertSame( 'miss', QueryCache::meta()['cache'] );

		foreach ( $tables as $table ) {
			Invalidator::invalidate( $table );
			QueryCache::resetStats();
			$resolver->getPostsForTerm( $term, $postTypes, 10, 1 );
			assertSame( 'miss', QueryCache::meta()['cache'], '归档缓存含快照，' . $table . ' 写入应失效' );
		}
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '列表缓存恒依赖 postmeta：无 meta_query 时写入也失效', function (): void {
	postsQueryFixture();
	resetCacheState();
	useConfig( cacheFixture() );
	CacheBackendFactory::setBackend( new RecordingCacheBackend() );

	try {
		$resolver = new ContentResolver();

		QueryCache::resetStats();
		$first = $resolver->getPostsForHome( array( 'post' ), 10, 1 );
		assertSame( 'miss', QueryCache::meta()['cache'] );
		assertTrue( isset( $first['items'][0]['meta'] ), '列表行应附带 meta 快照' );

		QueryCache::resetStats();
		$hit = $resolver->getPostsForHome( array( 'post' ), 10, 1 );
		assertSame( 'hit', QueryCache::meta()['cache'] );
		assertSame( $first, $hit, '命中缓存应原样返回含快照的结果' );

		// 列表行带 meta 快照，即使本次没有 meta_query，postmeta 写入也应失效。
		Invalidator::invalidate( 'postmeta' );
		QueryCache::resetStats();
		$resolver->getPostsForHome( array( 'post' ), 10, 1 );
		assertSame( 'miss', QueryCache::meta()['cache'], '无 meta_query 时 postmeta 写入也应失效' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );
