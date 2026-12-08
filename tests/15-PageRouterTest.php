<?php
declare( strict_types=1 );

use App\Application;
use App\Frontend\PageRouter;
use App\Frontend\Permalink;
use App\Frontend\Theme;
use App\Http\Request;
use App\Http\Response;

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
 * 分发出一个前端响应；options 可补 query 与额外夹具行（表名 => 行列表）。
 *
 * @param string $uri 请求路径
 * @param string $theme 主题名
 * @param array<string, mixed> $options query 查询串与 rows 额外夹具行
 * @return Response 前端响应
 */
function frontendResponse( string $uri, string $theme = 'default', array $options = array() ): Response {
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

	foreach ( $options['rows'] ?? array() as $table => $rows ) {
		foreach ( $rows as $row ) {
			$wpdb->insert( (string) $table, $row );
		}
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

function frontendBody( string $uri, string $theme = 'default', bool $stripDebug = true, array $query = array() ): string {
	return responseBody( frontendResponse( $uri, $theme, array( 'query' => $query ) ), $stripDebug );
}

test( '首页命中当前主题模板并输出最新文章，条数按主题配置', function (): void {
	$home = frontendBody( '/' );

	assertTrue( str_contains( $home, 'default · 首页' ) );

	// 首页类型由主题配置决定，断言只覆盖当前配置的类型，避免受主题调整影响。
	$fixtureIds = array(
		'post'  => array( 5, 2, 1 ),
		'radio' => array( 95 ),
	);

	foreach ( Theme::routes()['home_post_types'] as $type ) {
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
	assertTrue( str_contains( $archive, 'Radio 95' ) );
	assertTrue( str_contains( $archive, 'href="/radio/95"' ) );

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

test( '详情页输出公开 meta，白名单外的键不展示', function (): void {
	$allow = static fn (): array => array( 'color' );
	add_filter( 'wkr_posts_public_meta', $allow );

	try {
		$body = frontendBody( '/post/1' );

		assertTrue( str_contains( $body, 'color: blue' ) );
		assertFalse( str_contains( $body, 'price: 10' ) );
	} finally {
		remove_filter( 'wkr_posts_public_meta', $allow );
	}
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
			"<?php\nreturn array( 'routes' => array( 'post_types' => array( 'post' => 'id', 'page' => 'post_name' ), 'segments' => array( 'post' => 'archives', 'page' => '' ) ) );\n",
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

test( '未匹配路径走主题 404 模板', function (): void {
	assertTrue( str_contains( frontendBody( '/unknown/thing' ), 'default · 404' ) );
	assertTrue( str_contains( frontendBody( '/post/1/2' ), 'default · 404' ) );
} );

test( '管理面板统一走根目录入口，不随主题变化', function (): void {
	$index   = frontendBody( '/admin' );
	$subpage = frontendBody( '/admin/settings' );

	assertTrue( str_contains( $index, '<h1>管理面板</h1>' ) );
	assertTrue( str_contains( $index, 'path: /admin' ) );
	assertTrue( str_contains( $subpage, 'path: /admin/settings' ) );
} );

test( '入口分流：admin 恒定走前端，api_only 其余路径走 API', function (): void {
	assertFalse( Application::isApiPath( '/admin', false ) );
	assertFalse( Application::isApiPath( '/admin/settings', true ) );
	assertFalse( Application::isApiPath( '/', false ) );
	assertFalse( Application::isApiPath( '/category/news', false ) );
	assertTrue( Application::isApiPath( '/api/query/posts', false ) );
	assertTrue( Application::isApiPath( '/api', false ) );
	assertTrue( Application::isApiPath( '/query/posts', true ) );
	assertTrue( Application::isApiPath( '/', true ) );
} );

test( '视图变量钩子可给首页与管理面板注入变量', function (): void {
	$front = static fn ( array $vars ): array => $vars + array( 'heading' => '前端钩子' );
	$admin = static fn ( array $vars ): array => $vars + array( 'heading' => '管理钩子' );

	add_filter( 'wkr_frontend_view_vars', $front );
	add_filter( 'wkr_admin_view_vars', $admin );

	try {
		assertTrue( str_contains( frontendBody( '/' ), '前端钩子' ) );
		assertTrue( str_contains( frontendBody( '/admin' ), '管理钩子' ) );
	} finally {
		remove_filter( 'wkr_frontend_view_vars', $front );
		remove_filter( 'wkr_admin_view_vars', $admin );
	}
} );

test( 'default 主题公共头部与页脚覆盖前端页面，不进入管理面板', function (): void {
	assertTrue( str_contains( frontendBody( '/' ), 'default · 公共头部' ) );
	assertTrue( str_contains( frontendBody( '/post/1' ), 'default · 公共页脚' ) );
	assertTrue( str_contains( frontendBody( '/category/missing' ), 'default · 公共页脚' ) );
	assertFalse( str_contains( frontendBody( '/admin' ), 'default · 公共页脚' ) );
} );

test( '列表查询保留默认 meta / term 预取', function (): void {
	// 分类列表固定包含带 meta / term 夹具的 post，不受首页类型配置影响。
	frontendBody( '/category/news' );

	$termsFound = false;
	$metaFound  = false;

	wp_cache_get( 1, 'wkr_post_terms', false, $termsFound );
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

test( '主题配置改为 config.php 的 routes 段', function (): void {
	$_SERVER['WKR_THEME'] = 'default';
	$config               = \App\Frontend\Theme::config();

	assertTrue( isset( $config['routes'] ) );
	assertTrue( is_array( \App\Frontend\Theme::routes()['post_types'] ) );
	assertTrue( is_file( \App\Frontend\Theme::root() . '/config.php' ) );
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
		assertSame( 10, $seen[0]['offset'] ?? null );
		assertSame( 11, $seen[0]['posts_per_page'] ?? null );
		assertTrue( str_contains( $body, 'href="/?paged=1"' ) );
	} finally {
		remove_filter( 'wkr_posts_pre_query', $capture );
	}
} );

test( '分页链接保留原有查询参数，非法页码回落第一页', function (): void {
	$_SERVER['REQUEST_URI'] = '/category/news?foo=bar';

	assertSame( '/category/news?foo=bar&paged=3', wkr_get_paged_url( 3 ) );
	assertSame( '/category/news?foo=bar&amp;paged=2', wkr_paged_url( 2 ) );
	assertSame( '', wkr_get_paged_url( 0 ) );

	$body = frontendBody( '/', 'default', false, array( 'paged' => 'abc' ) );

	assertFalse( str_contains( $body, 'href="/?paged=' ) );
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
			"<?php\nreturn array( 'routes' => array( 'post_types' => array( 'post' => 'id', 'radio' => 'id', 'page' => 'post_name', 'product' => 'id' ), 'taxonomies' => array( 'news' => 'post' ), 'segments' => array( 'post' => 'stories', 'radio' => 'stories', 'page' => '', 'product' => 'news' ) ) );\n"
		);
		$_SERVER['WKR_THEME'] = $theme;

		assertSame( array( 'post' => 'stories', 'page' => '' ), Theme::routes()['segments'] );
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
		tempTheme( $theme, "<?php\nreturn array( 'routes' => array( 'post_types' => 'bad', 'segments' => 'bad' ) );\n" );
		$config = Theme::config();
		$after  = is_file( $log ) ? (string) file_get_contents( $log ) : '';
		$added  = substr( $after, strlen( $before ) );

		assertTrue( str_contains( $added, '主题 ' . $theme ) );
		assertTrue( str_contains( $added, 'post_types 不是数组' ) );
		assertTrue( str_contains( $added, 'segments 不是数组' ) );
		assertSame( array(), $config['routes']['post_types'] );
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
		tempTheme( $theme, "<?php\nreturn array( 'routes' => array() );\n" );
		$response = frontendResponse( '/', $theme );

		assertSame( 404, $response->status() );
		assertSame( '<h1>404</h1>', responseBody( $response, false ) );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( '根目录同 slug 多篇文章时固定取 ID 最大的一篇', function (): void {
	$rows = array(
		'posts' => array(
			array( 'ID' => 97, 'post_title' => 'Low', 'post_name' => 'shared', 'post_type' => 'page', 'post_status' => 'publish' ),
			array( 'ID' => 98, 'post_title' => 'High', 'post_name' => 'shared', 'post_type' => 'page', 'post_status' => 'publish' ),
		),
	);
	$body = responseBody( frontendResponse( '/shared', 'default', array( 'rows' => $rows ) ) );

	assertTrue( str_contains( $body, 'title: High' ) );
	assertFalse( str_contains( $body, 'title: Low' ) );
} );
