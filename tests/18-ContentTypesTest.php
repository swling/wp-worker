<?php
declare( strict_types=1 );

use App\Frontend\Permalink;
use App\Schema\ContentSchema;
use App\Schema\PostTypes;
use App\Schema\Taxonomies;

/**
 * 内容类型声明封装：内置基线、主题覆盖、双向关联与职责边界。
 */

test( '类型声明类读取全部声明与双向关联', function (): void {
	$theme    = wkrTestThemeName( 'catalog_test' );
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		tempTheme(
			$theme,
			"<?php\nreturn [ 'taxonomies' => [ 'category' => [ 'post_types' => [ 'post', 'radio' ] ], 'genre' => [ 'label' => 'Genre', 'text_domain' => 'catalog_test', 'post_types' => [ 'radio' ] ] ], 'post_types' => [ 'page' => [ 'url_identifier' => 'post_name', 'url_prefix' => '' ], 'post' => [ 'url_identifier' => 'id', 'url_prefix' => 'archives' ], 'radio' => [ 'label' => 'Radio', 'text_domain' => 'catalog_test', 'url_identifier' => 'id', 'url_prefix' => 'radio', 'writable' => false ] ], 'home_post_types' => [ 'radio' ], 'per_page' => [ 'home' => 7, 'archive' => 9 ] ];\n"
		);
		$_SERVER['WKR_THEME'] = $theme;

		assertSame( array( 'page' => 'post_name', 'post' => 'id', 'radio' => 'id' ), PostTypes::getAll() );
		assertSame( array( 'page', 'post', 'radio' ), PostTypes::getNames() );
		assertTrue( PostTypes::has( 'radio' ) );
		assertFalse( PostTypes::has( 'missing' ) );
		assertSame( 'post_name', PostTypes::getUrlIdentifier( 'page' ) );
		assertSame( '', PostTypes::getUrlIdentifier( 'missing' ) );

		assertSame(
			array(
				'page'  => array( 'label' => 'Page', 'text_domain' => 'wkr', 'url_identifier' => 'post_name', 'url_prefix' => '', 'writable' => true ),
				'post'  => array( 'label' => 'Post', 'text_domain' => 'wkr', 'url_identifier' => 'id', 'url_prefix' => 'archives', 'writable' => true ),
				'radio' => array( 'label' => 'Radio', 'text_domain' => 'catalog_test', 'url_identifier' => 'id', 'url_prefix' => 'radio', 'writable' => false ),
			),
			PostTypes::getDefinitions()
		);
		assertSame( 'Post', PostTypes::getLabel( 'post' ) );
		assertSame( 'Page', PostTypes::getLabel( 'page' ) );
		assertSame( 'Radio', PostTypes::getLabel( 'radio' ) );
		assertSame( '', PostTypes::getLabel( 'missing' ) );
		assertSame( 'wkr', PostTypes::getTextDomain( 'post' ), '内置类型用 wkr 域' );
		assertSame( 'wkr', PostTypes::getTextDomain( 'page' ) );
		assertSame( 'catalog_test', PostTypes::getTextDomain( 'radio' ), '主题新增类型带自己的域' );
		assertSame( '', PostTypes::getTextDomain( 'missing' ) );
		assertSame( array( 'page', 'post' ), PostTypes::getWritableNames() );
		assertTrue( PostTypes::isWritable( 'post' ) );
		assertFalse( PostTypes::isWritable( 'radio' ) );
		assertFalse( PostTypes::isWritable( 'missing' ) );

		assertSame( array( 'category' => array( 'post', 'radio' ), 'genre' => array( 'radio' ), 'post_tag' => array( 'post' ) ), Taxonomies::getAll() );
		assertSame( array( 'category', 'genre', 'post_tag' ), Taxonomies::getNames() );
		assertSame( 'Category', Taxonomies::getLabel( 'category' ) );
		assertSame( 'Genre', Taxonomies::getLabel( 'genre' ) );
		assertSame( 'Tag', Taxonomies::getLabel( 'post_tag' ) );
		assertSame( '', Taxonomies::getLabel( 'missing' ) );
		assertSame( 'wkr', Taxonomies::getTextDomain( 'category' ) );
		assertSame( 'catalog_test', Taxonomies::getTextDomain( 'genre' ), '主题新增分类法带自己的域' );
		assertSame( '', Taxonomies::getTextDomain( 'missing' ) );
		assertSame(
			array( 'category' => 'Category', 'genre' => 'Genre', 'post_tag' => 'Tag' ),
			Taxonomies::getLabels()
		);
		assertTrue( Taxonomies::has( 'genre' ) );
		assertFalse( Taxonomies::has( 'missing' ) );
		assertSame( array( 'post', 'radio' ), Taxonomies::getPostTypesFor( 'category' ) );
		assertSame( array(), Taxonomies::getPostTypesFor( 'missing' ) );
		assertTrue( Taxonomies::isHierarchical( 'category' ), '主题未声明时继承内置 category 的层级标记' );
		assertFalse( Taxonomies::isHierarchical( 'genre' ), '主题新增分类法未声明时按缺省非层级处理' );
		assertFalse( Taxonomies::isHierarchical( 'missing' ) );
		assertSame( array( 'category', 'genre' ), PostTypes::getTaxonomiesFor( 'radio' ) );
		assertSame( array( 'category', 'post_tag' ), PostTypes::getTaxonomiesFor( 'post' ) );
		assertSame( array(), PostTypes::getTaxonomiesFor( 'missing' ) );

		assertSame( array( 'radio' ), ContentSchema::getHomePostTypes() );
		assertSame( 7, ContentSchema::getHomePerPage() );
		assertSame( 9, ContentSchema::getArchivePerPage() );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( '主题无有效配置时使用内置 post/page/category/post_tag', function (): void {
	$theme    = wkrTestThemeName( 'catalog_empty_test' );
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		tempTheme( $theme, "<?php\nreturn [];\n" );
		$_SERVER['WKR_THEME'] = $theme;

		assertSame( array( 'post' => 'id', 'page' => 'post_name' ), PostTypes::getAll() );
		assertSame( array( 'post', 'page' ), PostTypes::getNames() );
		assertSame( array( 'post', 'page' ), PostTypes::getWritableNames() );
		assertTrue( PostTypes::isWritable( 'post' ) );
		assertTrue( PostTypes::isWritable( 'page' ) );
		assertSame( 'Post', PostTypes::getLabel( 'post' ) );
		assertSame( 'Page', PostTypes::getLabel( 'page' ) );
		assertSame( 'wkr', PostTypes::getTextDomain( 'post' ) );
		assertSame( array( 'category' => array( 'post' ), 'post_tag' => array( 'post' ) ), Taxonomies::getAll() );
		assertSame( 'Category', Taxonomies::getLabel( 'category' ) );
		assertSame( 'Tag', Taxonomies::getLabel( 'post_tag' ) );
		assertSame( 'wkr', Taxonomies::getTextDomain( 'category' ) );
		assertSame( array( 'category', 'post_tag' ), Taxonomies::getNames() );
		assertSame( array( 'category', 'post_tag' ), PostTypes::getTaxonomiesFor( 'post' ) );
		assertSame( array( 'post' ), Taxonomies::getPostTypesFor( 'category' ) );
		assertSame( array( 'post' ), ContentSchema::getHomePostTypes() );
		assertSame( 10, ContentSchema::getHomePerPage() );
		assertSame( 10, ContentSchema::getArchivePerPage() );
		assertSame( '/post/7', Permalink::buildPostUrl( 'post', array( 'ID' => 7 ) ) );
		assertSame( '/about', Permalink::buildPostUrl( 'page', array( 'post_name' => 'about' ) ) );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( '非法 text_domain 回落到 wkr', function (): void {
	$theme    = wkrTestThemeName( 'catalog_bad_domain_test' );
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		$config = "<?php\nreturn [ 'taxonomies' => [ 'category' => [ 'label' => 'Category', 'text_domain' => 'bad domain', 'post_types' => [ 'post' ] ] ], 'post_types' => [ 'post' => [ 'label' => 'Post', 'text_domain' => '', 'url_identifier' => 'id', 'url_prefix' => 'post' ] ] ];\n";
		tempTheme( $theme, $config );
		$_SERVER['WKR_THEME'] = $theme;

		assertSame( 'wkr', PostTypes::getTextDomain( 'post' ) );
		assertSame( 'wkr', Taxonomies::getTextDomain( 'category' ) );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( 'default 主题样板：新增类型与分类法按自己的域命中主题词表', function (): void {
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		$_SERVER['WKR_THEME'] = 'default';

		assertSame( 'Radio', PostTypes::getLabel( 'radio' ) );
		assertSame( 'default', PostTypes::getTextDomain( 'radio' ) );
		assertSame( 'Country', Taxonomies::getLabel( 'country' ) );
		assertSame( 'default', Taxonomies::getTextDomain( 'country' ) );
		assertTrue( Taxonomies::isHierarchical( 'category' ), '内置 category 是层级分类' );
		assertFalse( Taxonomies::isHierarchical( 'post_tag' ), '内置 post_tag 是标签分类' );
		assertFalse( Taxonomies::isHierarchical( 'country' ) );
		assertFalse( Taxonomies::isHierarchical( 'region' ) );
		assertFalse( Taxonomies::isHierarchical( 'genre' ) );
		assertFalse( Taxonomies::isHierarchical( 'language' ) );

		assertSame(
			'电台',
			__( PostTypes::getLabel( 'radio' ), PostTypes::getTextDomain( 'radio' ) ),
			'主题新增类型按声明的域命中主题词表'
		);
		assertSame(
			'国家',
			__( Taxonomies::getLabel( 'country' ), Taxonomies::getTextDomain( 'country' ) ),
			'主题新增分类法按声明的域命中主题词表'
		);

		assertSame( 'wkr', PostTypes::getTextDomain( 'post' ), '内置类型仍用 wkr 域' );
		assertSame( 'wkr', Taxonomies::getTextDomain( 'category' ), '内置分类法仍用 wkr 域' );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( 'URL 反查留在 Permalink，类型声明类不碰 URL', function (): void {
	assertTrue( method_exists( Permalink::class, 'getPostTypeByPrefix' ) );
	assertFalse( method_exists( PostTypes::class, 'getPostTypeForSegment' ) );
	assertFalse( method_exists( Taxonomies::class, 'getPostTypeForSegment' ) );
} );

test( '业务代码只经类型声明类读取 post_types 与 taxonomies', function (): void {
	$root  = dirname( __DIR__ );
	$files = array(
		'src/Frontend/Permalink.php',
		'src/Frontend/PageRouter.php',
		'src/Function/frontend.php',
		'dashboard/index.php',
	);

	foreach ( $files as $file ) {
		$source = (string) file_get_contents( $root . '/' . $file );
		assertFalse( str_contains( $source, "['post_types']" ), $file . ' 仍在直读 post_types 声明' );
		assertFalse( str_contains( $source, "['taxonomies']" ), $file . ' 仍在直读 taxonomies 声明' );
	}
} );
