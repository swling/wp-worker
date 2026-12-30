<?php
declare( strict_types=1 );

use App\DB\Table\Posts;
use App\Frontend\ContentResolver;
use App\Permission\PostQueryPermission;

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
	$medoo->insert( 'posts', $row( array( 'ID' => 4, 'post_type' => 'page', 'post_title' => 'closed page', 'post_name' => 'closed-page', 'post_status' => 'closed', 'post_date' => '2026-01-04 00:00:00' ) ) );
	$medoo->insert( 'term_relationships', array( 'object_id' => 3, 'term_taxonomy_id' => 100 ) );

	$allow = static fn ( array $statuses ): array => array( ...$statuses, 'closed' );
	add_filter( 'wkr_posts_public_statuses', $allow );

	try {
		$resolver = new ContentResolver();

		$ident = static fn ( string $slug ): array => array( 'param' => 'post_name', 'field' => 'post_name', 'value' => $slug );
		assertSame( 1, $resolver->getPost( 'post', $ident( 'live' ) )['ID'] );
		assertSame( 3, $resolver->getPost( 'post', $ident( 'closed' ) )['ID'] );
		assertTrue( $resolver->getPost( 'post', $ident( 'draft' ) ) === null );
		assertSame( 4, $resolver->getPage( 'closed-page' )['ID'] );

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

test( '单元素数组状态与标量共用行级缓存，写后按行值精确失效', static function (): void {
	$wpdb  = postsQueryFixture();
	$medoo = $wpdb->medoo();
	$medoo->exec( 'DELETE FROM wp_posts' );
	$medoo->insert( 'posts', array( 'ID' => 10, 'post_title' => 'Live', 'post_name' => 'live', 'post_type' => 'post', 'post_status' => 'publish' ) );

	$posts = new Posts( array( 'uniqueKeys' => array( array( 'ID', 'post_type', 'post_status' ) ) ) );
	$where = array(
		'ID'          => 10,
		'post_type'   => 'post',
		'post_status' => PostQueryPermission::publicStatuses(),
	);
	assertSame( array( 'publish' ), $where['post_status'] );

	$queries = $medoo->queryCount();
	assertSame( 10, $posts->find( $where )['ID'] );
	assertSame( $queries + 1, $medoo->queryCount(), '首次查询回源一次' );

	$queries = $medoo->queryCount();
	assertSame( 10, $posts->find( $where )['ID'] );
	assertSame( $queries, $medoo->queryCount(), '单元素数组条件命中行级缓存' );

	$scalarWhere                = $where;
	$scalarWhere['post_status'] = 'publish';
	$queries                    = $medoo->queryCount();
	assertSame( 10, $posts->find( $scalarWhere )['ID'] );
	assertSame( $queries, $medoo->queryCount(), '标量条件与单元素数组共用同一缓存键' );

	$posts->update( array( 'post_title' => 'Updated' ), array( 'ID' => 10 ) );
	$queries = $medoo->queryCount();
	assertSame( 'Updated', $posts->find( $where )['post_title'] );
	assertSame( $queries + 1, $medoo->queryCount(), '写后按行值算出的身份键精确失效' );

	$allow = static fn ( array $statuses ): array => array( ...$statuses, 'closed' );
	add_filter( 'wkr_posts_public_statuses', $allow );
	try {
		$where['post_status'] = PostQueryPermission::publicStatuses();
		assertSame( array( 'publish', 'closed' ), $where['post_status'] );
		$queries = $medoo->queryCount();
		assertSame( 10, $posts->find( $where )['ID'] );
		assertSame( $queries + 1, $medoo->queryCount(), '多个状态走 IN 条件，不进身份缓存' );
	} finally {
		remove_filter( 'wkr_posts_public_statuses', $allow );
	}
} );

test( '详情页按主键读复用主键行级缓存，公开状态变化不影响命中', static function (): void {
	$wpdb  = postsQueryFixture();
	$medoo = $wpdb->medoo();
	$medoo->exec( 'DELETE FROM wp_posts' );
	$medoo->insert( 'posts', array( 'ID' => 20, 'post_title' => 'Live', 'post_name' => 'live', 'post_type' => 'post', 'post_status' => 'publish' ) );

	$posts    = new Posts();
	$resolver = new ContentResolver();
	$ident    = static fn ( int $id ): array => array( 'param' => 'id', 'field' => 'ID', 'value' => $id );

	$queries = $medoo->queryCount();
	assertSame( 20, $resolver->getPost( 'post', $ident( 20 ) )['ID'] );
	assertSame( $queries + 1, $medoo->queryCount(), '首次按主键查库一次' );

	$queries = $medoo->queryCount();
	assertSame( 'Live', $posts->get( 20 )['post_title'] );
	assertSame( $queries, $medoo->queryCount(), '按主键读文章复用详情页填入的主键缓存' );

	$allow = static fn ( array $statuses ): array => array( ...$statuses, 'closed' );
	add_filter( 'wkr_posts_public_statuses', $allow );
	try {
		$queries = $medoo->queryCount();
		assertSame( 20, $resolver->getPost( 'post', $ident( 20 ) )['ID'] );
		assertSame( $queries, $medoo->queryCount(), '新增公开状态后仍命中主键缓存' );
	} finally {
		remove_filter( 'wkr_posts_public_statuses', $allow );
	}

	assertTrue( $resolver->getPost( 'page', $ident( 20 ) ) === null, '类型不符返回 null' );

	$posts->update( array( 'post_status' => 'draft' ), array( 'ID' => 20 ) );
	assertTrue( $resolver->getPost( 'post', $ident( 20 ) ) === null, '写后主键缓存失效，非公开状态返回 null' );
} );

test( '详情页按 post_name 读复用行级缓存，写后按旧新身份精确失效', static function (): void {
	$wpdb  = postsQueryFixture();
	$medoo = $wpdb->medoo();
	$medoo->exec( 'DELETE FROM wp_posts' );
	$medoo->insert( 'posts', array( 'ID' => 30, 'post_title' => 'Live', 'post_name' => 'live', 'post_type' => 'post', 'post_status' => 'publish' ) );

	$posts    = new Posts();
	$resolver = new ContentResolver();
	$ident    = static fn ( string $slug ): array => array( 'param' => 'slug', 'field' => 'post_name', 'value' => $slug );

	$queries = $medoo->queryCount();
	assertSame( 30, $resolver->getPost( 'post', $ident( 'live' ) )['ID'] );
	assertSame( $queries + 1, $medoo->queryCount(), '首次按 post_name 查库一次' );

	$queries = $medoo->queryCount();
	assertSame( 'Live', $posts->find( array( 'post_type' => 'post', 'post_name' => 'live' ) )['post_title'] );
	assertSame( $queries, $medoo->queryCount(), '按 post_type + post_name 读复用详情页填入的行级缓存' );

	$allow = static fn ( array $statuses ): array => array( ...$statuses, 'closed' );
	add_filter( 'wkr_posts_public_statuses', $allow );
	try {
		$queries = $medoo->queryCount();
		assertSame( 30, $resolver->getPost( 'post', $ident( 'live' ) )['ID'] );
		assertSame( $queries, $medoo->queryCount(), '新增公开状态后仍命中行级缓存' );
	} finally {
		remove_filter( 'wkr_posts_public_statuses', $allow );
	}

	assertTrue( $resolver->getPost( 'page', $ident( 'live' ) ) === null, '类型不符返回 null' );

	$posts->update( array( 'post_name' => 'moved' ), array( 'ID' => 30 ) );
	assertTrue( $resolver->getPost( 'post', $ident( 'live' ) ) === null, '旧 slug 身份键失效' );
	assertSame( 30, $resolver->getPost( 'post', $ident( 'moved' ) )['ID'], '新 slug 能查到文章' );
} );

test( 'getPage 按 post_type + post_name 复用行级缓存，写后精确失效', static function (): void {
	$wpdb  = postsQueryFixture();
	$medoo = $wpdb->medoo();
	$medoo->exec( 'DELETE FROM wp_posts' );
	$medoo->insert( 'posts', array( 'ID' => 40, 'post_title' => 'Contact', 'post_name' => 'contact', 'post_type' => 'page', 'post_status' => 'publish', 'post_date' => '2026-01-01 00:00:00' ) );
	$medoo->insert( 'posts', array( 'ID' => 42, 'post_title' => 'Draft', 'post_name' => 'about', 'post_type' => 'page', 'post_status' => 'draft', 'post_date' => '2026-01-03 00:00:00' ) );

	$posts    = new Posts();
	$resolver = new ContentResolver();

	$queries = $medoo->queryCount();
	assertSame( 40, $resolver->getPage( 'contact' )['ID'] );
	assertSame( $queries + 1, $medoo->queryCount(), '首次查库一次' );

	$queries = $medoo->queryCount();
	assertSame( 40, $resolver->getPage( 'contact' )['ID'] );
	assertSame( $queries, $medoo->queryCount(), '命中行级缓存' );

	$queries = $medoo->queryCount();
	assertSame( 'Contact', $posts->find( array( 'post_type' => 'page', 'post_name' => 'contact' ) )['post_title'] );
	assertSame( $queries, $medoo->queryCount(), '与详情页共用同一组身份缓存' );

	assertTrue( $resolver->getPage( 'about' ) === null, '非公开状态返回 null' );

	$posts->update( array( 'post_status' => 'draft' ), array( 'ID' => 40 ) );
	assertTrue( $resolver->getPage( 'contact' ) === null, '写后身份键失效' );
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
