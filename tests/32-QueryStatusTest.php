<?php
declare( strict_types=1 );

use App\Frontend\ContentResolver;

/**
 * 公开读路径统一走 PostStatuses：前端页面入口与单条查询接口。
 */

test( '前端页面入口按公开状态取内容，钩子新增状态同步生效', static function (): void {
	$wpdb  = postsQueryFixture();
	$medoo = $wpdb->medoo();
	$medoo->exec( 'DELETE FROM wp_posts' );

	$row = static fn ( array $values ): array => array_merge(
		array(
			'post_author'            => 0,
			'post_date'              => '',
			'post_date_gmt'          => '',
			'post_content'           => '',
			'post_excerpt'           => '',
			'post_password'          => '',
			'to_ping'                => '',
			'pinged'                 => '',
			'post_modified'          => '',
			'post_modified_gmt'      => '',
			'post_content_filtered'  => '',
			'post_parent'            => 0,
			'guid'                   => '',
			'menu_order'             => 0,
			'post_type'              => 'post',
			'post_mime_type'         => '',
			'comment_count'          => 0,
		),
		$values
	);

	$medoo->insert( 'posts', $row( array( 'ID' => 1, 'post_title' => 'live', 'post_name' => 'live', 'post_status' => 'publish', 'post_date' => '2026-01-01 00:00:00' ) ) );
	$medoo->insert( 'posts', $row( array( 'ID' => 2, 'post_title' => 'draft', 'post_name' => 'draft', 'post_status' => 'draft', 'post_date' => '2026-01-02 00:00:00' ) ) );
	$medoo->insert( 'posts', $row( array( 'ID' => 3, 'post_title' => 'closed', 'post_name' => 'closed', 'post_status' => 'closed', 'post_date' => '2026-01-03 00:00:00' ) ) );
	$medoo->insert( 'term_relationships', array( 'object_id' => 3, 'term_taxonomy_id' => 100 ) );

	$allow = static fn ( array $statuses ): array => array( ...$statuses, 'closed' );
	add_filter( 'wkr_posts_public_statuses', $allow );

	try {
		$resolver = new ContentResolver();

		$ident = static fn ( string $slug ): array => array( 'param' => 'post_name', 'field' => 'post_name', 'value' => $slug );
		assertSame( 1, $resolver->getPost( 'post', $ident( 'live' ) )['ID'] );
		assertSame( 3, $resolver->getPost( 'post', $ident( 'closed' ) )['ID'] );
		assertTrue( $resolver->getPost( 'post', $ident( 'draft' ) ) === null );
		assertSame( 3, $resolver->getRootPost( array( 'post' ), 'closed' )['ID'] );

		$homeIds = array_column( $resolver->getPostsForHome( array( 'post' ), 10 )['items'], 'ID' );
		$termIds = array_column(
			$resolver->getPostsForTerm( array( 'taxonomy' => 'category', 'term_id' => 10 ), array( 'post' ), 10 )['items'],
			'ID'
		);
		sort( $homeIds );
		sort( $termIds );
		assertSame( array( 1, 3 ), $homeIds );
		assertSame( array( 1, 3 ), $termIds );
	} finally {
		remove_filter( 'wkr_posts_public_statuses', $allow );
	}
} );

test( '单条查询接口：公开状态人人可读，非公开状态按作者归属裁决', static function (): void {
	$level    = error_reporting( 0 );
	$database = postActionFixture(
		array(
			7 => array( 'author' ),
			8 => array( 'editor' ),
			9 => array( 'author' ),
		),
		array(
			array( 'ID' => 101, 'post_author' => 7, 'post_status' => 'publish', 'post_title' => 'Public' ),
			array( 'ID' => 102, 'post_author' => 7, 'post_status' => 'draft', 'post_title' => 'Draft' ),
			array( 'ID' => 103, 'post_author' => 8, 'post_status' => 'private', 'post_title' => 'Private' ),
		)
	);

	$public = queryAction( $database, '/api/query/post', null, array( 'id' => '101' ) );
	assertSame( 200, $public['status'] );
	assertSame( 'Public', $public['data']['post_title'] );

	$anonymous = queryAction( $database, '/api/query/post', null, array( 'id' => '102' ) );
	assertSame( 403, $anonymous['status'] );
	assertSame( 'forbidden', $anonymous['error']['code'] );

	$otherAuthor = queryAction( $database, '/api/query/post', 9, array( 'id' => '102' ) );
	assertSame( 403, $otherAuthor['status'] );

	$missing = queryAction( $database, '/api/query/post', null, array( 'id' => '999' ) );
	assertSame( 404, $missing['status'] );
	assertSame( 'post_not_found', $missing['error']['code'] );

	$own = queryAction( $database, '/api/query/post', 7, array( 'id' => '102' ) );
	assertSame( 200, $own['status'] );
	assertSame( 'Draft', $own['data']['post_title'] );

	$managed = queryAction( $database, '/api/query/post', 8, array( 'id' => '103' ) );
	assertSame( 200, $managed['status'] );
	assertSame( 'Private', $managed['data']['post_title'] );

	error_reporting( $level );
} );
