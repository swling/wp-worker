<?php
declare( strict_types=1 );

use App\WP\Query\PostsQuery;

/**
 * 验证根目录 default-hooks.php 的 wpapi_posts_clauses filter 在真实查询链路中生效：
 * 搜索条件被改为只匹配 post_title，不再匹配 post_content。
 */
test( 'default-hooks.php：搜索 filter 通过 clauses 钩子生效', static function (): void {
	$wpdb  = postsQueryFixture();
	$medoo = $wpdb->medoo();
	$medoo->insert( 'posts', array(
		'ID'          => 8,
		'post_title'  => 'Plain Title',
		'post_content' => 'Zephyr in body',
		'post_type'   => 'post',
		'post_status' => 'publish',
		'post_date'   => '2026-01-08 00:00:00',
	) );
	$medoo->insert( 'posts', array(
		'ID'          => 9,
		'post_title'  => 'Zephyr in title',
		'post_content' => 'nothing',
		'post_type'   => 'post',
		'post_status' => 'publish',
		'post_date'   => '2026-01-09 00:00:00',
	) );

	$query = new PostsQuery();
	$rows  = $query->query( array( 's' => 'Zephyr' ) );

	assertSame( array( 9 ), postsQueryIds( $rows ) );

	$selects = array_values( array_filter(
		$wpdb->queries,
		static fn ( array $q ): bool => str_starts_with( $q[0], 'SELECT' )
	) );
	$searchSql = $selects[0][0] ?? '';
	assertTrue( str_contains( $searchSql, 'post_title LIKE' ) );
	assertFalse( str_contains( $searchSql, 'post_content LIKE' ) );
} );
