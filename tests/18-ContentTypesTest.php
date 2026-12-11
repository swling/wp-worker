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
	$theme    = 'catalog_test';
	$previous = $_SERVER['WKR_THEME'] ?? null;

	try {
		tempTheme(
			$theme,
			"<?php\nreturn [ 'taxonomies' => [ 'category' => [ 'post_types' => [ 'post', 'radio' ] ], 'genre' => [ 'post_types' => [ 'radio' ] ] ], 'post_types' => [ 'page' => [ 'url_identifier' => 'post_name', 'url_prefix' => '' ], 'post' => [ 'url_identifier' => 'id', 'url_prefix' => 'archives' ], 'radio' => [ 'url_identifier' => 'id', 'url_prefix' => 'radio', 'writable' => false ] ], 'home_post_types' => [ 'radio' ], 'per_page' => [ 'home' => 7, 'archive' => 9 ] ];\n"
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
				'page'  => array( 'label' => 'Page', 'url_identifier' => 'post_name', 'url_prefix' => '', 'writable' => true ),
				'post'  => array( 'label' => 'Post', 'url_identifier' => 'id', 'url_prefix' => 'archives', 'writable' => true ),
				'radio' => array( 'url_identifier' => 'id', 'url_prefix' => 'radio', 'writable' => false, 'label' => 'radio' ),
			),
			PostTypes::getDefinitions()
		);
		assertSame( 'Post', PostTypes::getLabel( 'post' ) );
		assertSame( 'Page', PostTypes::getLabel( 'page' ) );
		assertSame( 'radio', PostTypes::getLabel( 'radio' ), '未声明 label 时用类型名' );
		assertSame( '', PostTypes::getLabel( 'missing' ) );
		assertSame( array( 'page', 'post' ), PostTypes::getWritableNames() );
		assertTrue( PostTypes::isWritable( 'post' ) );
		assertFalse( PostTypes::isWritable( 'radio' ) );
		assertFalse( PostTypes::isWritable( 'missing' ) );

		assertSame( array( 'category' => array( 'post', 'radio' ), 'genre' => array( 'radio' ), 'post_tag' => array( 'post' ) ), Taxonomies::getAll() );
		assertSame( array( 'category', 'genre', 'post_tag' ), Taxonomies::getNames() );
		assertSame( 'Category', Taxonomies::getLabel( 'category' ) );
		assertSame( 'genre', Taxonomies::getLabel( 'genre' ), '未声明 label 时用分类法名' );
		assertSame( 'Tag', Taxonomies::getLabel( 'post_tag' ) );
		assertSame( '', Taxonomies::getLabel( 'missing' ) );
		assertSame(
			array( 'category' => 'Category', 'genre' => 'genre', 'post_tag' => 'Tag' ),
			Taxonomies::getLabels()
		);
		assertTrue( Taxonomies::has( 'genre' ) );
		assertFalse( Taxonomies::has( 'missing' ) );
		assertSame( array( 'post', 'radio' ), Taxonomies::getPostTypesFor( 'category' ) );
		assertSame( array(), Taxonomies::getPostTypesFor( 'missing' ) );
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
	$theme    = 'catalog_empty_test';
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
		assertSame( array( 'category' => array( 'post' ), 'post_tag' => array( 'post' ) ), Taxonomies::getAll() );
		assertSame( 'Category', Taxonomies::getLabel( 'category' ) );
		assertSame( 'Tag', Taxonomies::getLabel( 'post_tag' ) );
		assertSame( array( 'category', 'post_tag' ), Taxonomies::getNames() );
		assertSame( array( 'category', 'post_tag' ), PostTypes::getTaxonomiesFor( 'post' ) );
		assertSame( array( 'post' ), Taxonomies::getPostTypesFor( 'category' ) );
		assertSame( array( 'post' ), ContentSchema::getHomePostTypes() );
		assertSame( 10, ContentSchema::getHomePerPage() );
		assertSame( 10, ContentSchema::getArchivePerPage() );
		assertSame( '/post/7', Permalink::url( 'post', array( 'ID' => 7 ) ) );
		assertSame( '/about', Permalink::url( 'page', array( 'post_name' => 'about' ) ) );
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
} );

test( 'URL 反查留在 Permalink，类型声明类不碰 URL', function (): void {
	assertTrue( method_exists( Permalink::class, 'typeForSegment' ) );
	assertTrue( method_exists( Permalink::class, 'rootPostTypes' ) );
	assertFalse( method_exists( PostTypes::class, 'getPostTypeForSegment' ) );
	assertFalse( method_exists( Taxonomies::class, 'getPostTypeForSegment' ) );
} );

test( '业务代码只经类型声明类读取 post_types 与 taxonomies', function (): void {
	$root  = dirname( __DIR__ );
	$files = array(
		'src/Frontend/Permalink.php',
		'src/Frontend/PageRouter.php',
		'src/Function/frontend.php',
		'src/Api/Module/Posts.php',
		'dashboard/index.php',
	);

	foreach ( $files as $file ) {
		$source = (string) file_get_contents( $root . '/' . $file );
		assertFalse( str_contains( $source, "['post_types']" ), $file . ' 仍在直读 post_types 声明' );
		assertFalse( str_contains( $source, "['taxonomies']" ), $file . ' 仍在直读 taxonomies 声明' );
	}
} );
