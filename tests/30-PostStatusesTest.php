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
		array( 'publish', 'future', 'private', 'pending', 'draft', 'auto-draft', 'trash', 'inherit' ),
		array_keys( PostStatuses::getAll() )
	);

	assertSame( __( 'Published', 'wkr' ), PostStatuses::getLabel( 'publish' ) );
	assertSame( '', PostStatuses::getLabel( 'bogus' ) );
	assertTrue( PostStatuses::has( 'publish' ) );
	assertFalse( PostStatuses::has( 'bogus' ) );
	assertSame( array(), PostStatuses::get( 'bogus' ) );

	assertSame( array( 'publish' ), PostStatuses::getPublicNames() );
	assertSame(
		array( 'publish', 'future', 'private', 'pending', 'draft', 'auto-draft' ),
		PostStatuses::getAdminNames()
	);
	assertSame( array( 'publish', 'pending', 'draft' ), PostStatuses::getEditorNames() );
	assertSame( array( 'publish', 'future', 'private', 'pending', 'draft' ), PostStatuses::getWritableNames() );
	assertSame( array( 'publish', 'future' ), PostStatuses::getPublicationNames() );
	assertSame(
		array(
			'publish' => __( 'Published', 'wkr' ),
			'pending' => __( 'Pending review', 'wkr' ),
			'draft'   => __( 'Draft', 'wkr' ),
		),
		PostStatuses::getEditorOptions()
	);
} );

test( 'PostStatuses 的 internal 状态不进编辑器与可写列表', static function (): void {
	$internal = array( 'auto-draft', 'trash', 'inherit' );

	foreach ( $internal as $name ) {
		assertTrue( (bool) PostStatuses::get( $name )['internal'] );
		assertFalse( in_array( $name, PostStatuses::getWritableNames(), true ) );
		assertFalse( in_array( $name, PostStatuses::getEditorNames(), true ) );
	}
} );

test( 'wkr_post_statuses 可覆盖内置属性、新增状态与删除状态', static function (): void {
	$override = static function ( array $statuses ): array {
		$statuses['publish']['public'] = false;
		$statuses['closed'] = array(
			'label'    => 'Closed',
			'public'   => true,
			'writable' => true,
		);
		unset( $statuses['trash'] );

		return $statuses;
	};

	add_filter( 'wkr_post_statuses', $override );
	PostStatuses::reset();

	try {
		assertSame( 'Closed', PostStatuses::getLabel( 'closed' ) );
		assertFalse( PostStatuses::has( 'trash' ) );
		assertSame( array(), PostStatuses::get( 'trash' ) );
		assertSame( array( 'closed' ), PostStatuses::getPublicNames() );
		assertTrue( in_array( 'closed', PostStatuses::getWritableNames(), true ) );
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
		assertSame( array( 'publish', 'pending', 'draft', 'closed' ), PostStatuses::getEditorNames() );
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

test( '内置文章状态的标签在声明处按 wkr 域翻译', static function (): void {
	$originals = array(
		'publish'    => 'Published',
		'future'     => 'Scheduled',
		'private'    => 'Private',
		'pending'    => 'Pending review',
		'draft'      => 'Draft',
		'auto-draft' => 'Auto-draft',
		'trash'      => 'Trash',
		'inherit'    => 'Inherit',
	);

	foreach ( $originals as $name => $original ) {
		assertSame( __( $original, 'wkr' ), PostStatuses::getLabel( $name ), "状态 {$name} 的标签未按域翻译" );
	}
} );

test( 'PostStatuses 状态表按 locale 缓存，同一 locale 内只构建一次，reset 后重建', static function (): void {
	$builds = 0;
	$count  = static function ( array $statuses ) use ( &$builds ): array {
		++$builds;

		return $statuses;
	};

	PostStatuses::reset();
	add_filter( 'wkr_post_statuses', $count );

	try {
		PostStatuses::getAll();
		PostStatuses::getPublicNames();
		PostStatuses::getEditorOptions();
		assertSame( 1, $builds, '同一 locale 的读取复用缓存，钩子只触发一次' );

		PostStatuses::reset();
		PostStatuses::getAll();
		assertSame( 2, $builds, 'reset 后重新构建状态表' );
	} finally {
		remove_filter( 'wkr_post_statuses', $count );
		PostStatuses::reset();
	}
} );
