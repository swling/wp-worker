<?php
declare( strict_types=1 );

use App\Api\Query\PostsQueryParamsParser;
use App\Permission\PostQueryPermission;
use App\Schema\PostStatuses;

/**
 * 文章状态集中声明：内置定义、属性读取与 wkr_post_statuses 钩子的覆盖与拓展。
 */

test( 'PostStatuses 内置状态带完整属性，读取方法按声明返回', static function (): void {
	assertSame(
		array( 'publish', 'future', 'private', 'pending', 'draft', 'wnd-closed', 'auto-draft', 'trash', 'inherit' ),
		array_keys( PostStatuses::getAll() )
	);

	assertSame( 'Published', PostStatuses::getLabel( 'publish' ) );
	assertSame( '', PostStatuses::getLabel( 'bogus' ) );
	assertTrue( PostStatuses::has( 'publish' ) );
	assertFalse( PostStatuses::has( 'bogus' ) );
	assertSame( array(), PostStatuses::get( 'bogus' ) );

	assertSame( array( 'publish' ), PostStatuses::getPublicNames() );
	assertSame(
		array( 'publish', 'future', 'private', 'pending', 'draft', 'wnd-closed', 'auto-draft' ),
		PostStatuses::getAdminNames()
	);
	assertSame( array( 'publish', 'pending', 'draft', 'wnd-closed' ), PostStatuses::getEditorNames() );
	assertSame( array( 'publish', 'future', 'private', 'pending', 'draft', 'wnd-closed' ), PostStatuses::getWritableNames() );
	assertTrue( PostStatuses::isWritable( 'draft' ) );
	assertFalse( PostStatuses::isWritable( 'trash' ) );
	assertFalse( PostStatuses::isWritable( 'bogus' ) );
	assertSame( array( 'publish', 'future' ), PostStatuses::getPublicationNames() );
	assertSame(
		array(
			'publish'    => 'Published',
			'pending'    => 'Pending review',
			'draft'      => 'Draft',
			'wnd-closed' => 'Closed',
		),
		PostStatuses::getEditorOptions()
	);
} );

test( 'PostStatuses 的 internal 状态不进编辑器与可写列表', static function (): void {
	$internal = array( 'auto-draft', 'trash', 'inherit' );

	foreach ( $internal as $name ) {
		assertTrue( (bool) PostStatuses::get( $name )['internal'] );
		assertFalse( in_array( $name, PostStatuses::getWritableNames(), true ) );
		assertFalse( PostStatuses::isWritable( $name ) );
		assertFalse( in_array( $name, PostStatuses::getEditorNames(), true ) );
	}
} );

test( 'wkr_post_statuses 可覆盖内置属性、新增状态与删除状态', static function (): void {
	$override = static function ( array $statuses ): array {
		$statuses['publish']['public'] = false;
		$statuses['closed'] = array(
			'label'       => 'Closed',
			'text_domain' => 'catalog',
			'public'      => true,
			'writable'    => true,
		);
		unset( $statuses['trash'] );

		return $statuses;
	};

	add_filter( 'wkr_post_statuses', $override );
	PostStatuses::reset();

	try {
		assertSame( 'Closed', PostStatuses::getLabel( 'closed' ) );
		assertSame( 'catalog', PostStatuses::getTextDomain( 'closed' ), '主题新增状态带自己的词表域' );
		assertSame( 'wkr', PostStatuses::getTextDomain( 'publish' ), '内置状态用 wkr 域' );
		assertSame( '', PostStatuses::getTextDomain( 'bogus' ) );
		assertFalse( PostStatuses::has( 'trash' ) );
		assertSame( array(), PostStatuses::get( 'trash' ) );
		assertSame( array( 'closed' ), PostStatuses::getPublicNames() );
		assertTrue( in_array( 'closed', PostStatuses::getWritableNames(), true ) );
		assertTrue( PostStatuses::isWritable( 'closed' ) );
		assertSame( array( 'publish', 'future', 'closed' ), PostStatuses::getPublicationNames(), 'closed 自动成为发布态' );

		// 缺省属性补全：新增状态未声明的键取 false、label 取空串。
		$closed = PostStatuses::get( 'closed' );
		assertFalse( (bool) $closed['internal'] );
		assertFalse( (bool) $closed['show_in_editor'] );
		assertSame( true, $closed['publication'], 'public 状态自动蕴含 publication' );
	} finally {
		remove_filter( 'wkr_post_statuses', $override );
		PostStatuses::reset();
	}

	assertFalse( PostStatuses::has( 'closed' ) );
	assertFalse( PostStatuses::isWritable( 'closed' ) );
	assertTrue( PostStatuses::has( 'trash' ) );
	assertSame( array( 'publish' ), PostStatuses::getPublicNames() );
} );

test( 'wkr_post_statuses 新增的状态可被公开查询与编辑器消费', static function (): void {
	$add = static function ( array $statuses ): array {
		$statuses['closed'] = array(
			'label'                     => 'Closed',
			'public'                    => true,
			'show_in_editor'            => true,
			'show_in_admin_status_list' => true,
			'writable'                  => true,
		);

		return $statuses;
	};

	add_filter( 'wkr_post_statuses', $add );
	PostStatuses::reset();

	try {
		$args = PostQueryPermission::applyQueryScope( PostsQueryParamsParser::parse( array( 'status' => 'closed' ) ), '' );
		assertSame( 'closed', $args['post_status'] );
		assertSame( array( 'publish', 'pending', 'draft', 'wnd-closed', 'closed' ), PostStatuses::getEditorNames() );
		assertSame( 'Closed', PostStatuses::getEditorOptions()['closed'] );
		assertSame( array( 'publish', 'future', 'closed' ), PostStatuses::getPublicationNames() );
	} finally {
		remove_filter( 'wkr_post_statuses', $add );
		PostStatuses::reset();
	}

	assertThrows(
		InvalidArgumentException::class,
		static fn () => PostQueryPermission::applyQueryScope( PostsQueryParamsParser::parse( array( 'status' => 'closed' ) ), '' )
	);
} );

test( '主题新增状态按声明的域命中主题词表译文', static function (): void {
	$add = static function ( array $statuses ): array {
		$statuses['archived'] = array(
			'label'       => 'Archive',
			'text_domain' => 'default',
			'public'      => false,
		);

		return $statuses;
	};

	add_filter( 'wkr_post_statuses', $add );
	PostStatuses::reset();

	try {
		assertSame( 'default', PostStatuses::getTextDomain( 'archived' ) );
		assertSame(
			'分类列表',
			__( PostStatuses::getLabel( 'archived' ), PostStatuses::getTextDomain( 'archived' ) ),
			'按声明的 default 域命中主题词表'
		);
	} finally {
		remove_filter( 'wkr_post_statuses', $add );
		PostStatuses::reset();
	}
} );

test( '内置文章状态只存英文原文，翻译由展示层按域完成', static function (): void {
	$originals = array(
		'publish'    => 'Published',
		'future'     => 'Scheduled',
		'private'    => 'Private',
		'pending'    => 'Pending review',
		'draft'      => 'Draft',
		'wnd-closed' => 'Closed',
		'auto-draft' => 'Auto-draft',
		'trash'      => 'Trash',
		'inherit'    => 'Inherit',
	);

	foreach ( $originals as $name => $original ) {
		assertSame( $original, PostStatuses::getLabel( $name ), "状态 {$name} 的标签不是英文原文" );
		assertSame( 'wkr', PostStatuses::getTextDomain( $name ) );
		assertSame(
			__( $original, PostStatuses::getTextDomain( $name ) ),
			__( PostStatuses::getLabel( $name ), PostStatuses::getTextDomain( $name ) ),
			'展示层按声明的域翻译'
		);
	}
} );

test( 'PostStatuses 状态表为进程级缓存，构建一次且不随语言变化', static function (): void {
	$builds = 0;
	$count  = static function ( array $statuses ) use ( &$builds ): array {
		++$builds;

		return $statuses;
	};

	PostStatuses::reset();
	add_filter( 'wkr_post_statuses', $count );

	$wanted = 'en_US';
	$locale = static function () use ( &$wanted ): string {
		return $wanted;
	};
	add_filter( 'wkr_locale', $locale );

	try {
		wkr_locale_reset();
		$enLabels = PostStatuses::getLabel( 'publish' );
		PostStatuses::getAll();
		PostStatuses::getPublicNames();
		PostStatuses::getEditorOptions();
		assertSame( 1, $builds, '进程内读取复用缓存，钩子只触发一次' );

		wkr_locale_reset();
		$wanted = 'zh_CN';
		PostStatuses::reset();
		assertSame( 'zh_CN', wkr_locale() );
		assertSame( $enLabels, PostStatuses::getLabel( 'publish' ), '声明只存原文，切换语言不改变标签' );
		assertSame( 2, $builds, 'reset 后重新构建状态表' );
	} finally {
		remove_filter( 'wkr_locale', $locale );
		remove_filter( 'wkr_post_statuses', $count );
		wkr_locale_reset();
		PostStatuses::reset();
	}
} );
