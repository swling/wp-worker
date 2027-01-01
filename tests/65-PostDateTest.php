<?php
declare( strict_types=1 );

use App\DB\Table\Posts;
use App\SiteOptions;

/**
 * 文章日期列校验与首次发布日期：合法格式、本地/GMT 配对、
 * 草稿与待审首次发布刷新发布日期，已发布内容与修订恢复保持原值。
 */

test( '日期列接受合法格式，空串视作未提供并补当前时间', function (): void {
	$database = postActionFixture( array( 7 => array( 'editor' ) ) );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array(
				'post_title'    => 'Dated',
				'post_date'     => '2030-01-01 08:00:00',
				'post_date_gmt' => '2030-01-01 00:00:00',
			),
		)
	);
	assertSame( 200, $created['status'] );
	$post = ( new Posts() )->get( (int) $created['data']['ID'] );
	assertSame( '2030-01-01 08:00:00', $post['post_date'] );
	assertSame( '2030-01-01 00:00:00', $post['post_date_gmt'] );

	$empty = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array( 'post' => array( 'post_title' => 'Empty Date', 'post_date' => '' ) )
	);
	assertSame( 200, $empty['status'] );
	$dated = ( new Posts() )->get( (int) $empty['data']['ID'] );
	$zone  = SiteOptions::getTimezoneString();
	$local = strtotime( (string) $dated['post_date'] . ' ' . $zone );
	assertTrue( abs( $local - time() ) <= 2 );
	assertSame( gmdate( 'Y-m-d H:i:s', $local ), $dated['post_date_gmt'] );
} );

test( '非法日期列返回 422 且定位到具体字段，原文不被改动', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'editor' ) ),
		array(
			array(
				'ID'             => 101,
				'post_title'     => 'Original',
				'post_author'    => 7,
				'post_status'    => 'draft',
				'post_date'      => '2020-01-01 00:00:00',
				'post_date_gmt'  => '2020-01-01 00:00:00',
			),
		)
	);

	$invalidValues = array(
		'2026-02-30 12:00:00',
		'0000-00-00 00:00:00',
		'2026-1-1 0:0:0',
		'not-a-date',
		12345,
	);
	foreach ( $invalidValues as $value ) {
		$body = postAction(
			$database,
			'/api/action/post/insert',
			7,
			array( 'post' => array( 'ID' => '101', 'post_date' => $value ) )
		);
		assertSame( 422, $body['status'] );
		assertSame( 'invalid_post_date', $body['error']['code'] );
		assertTrue( isset( $body['error']['errors']['post_date'] ) );
	}

	$gmt = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array( 'post' => array( 'ID' => '101', 'post_date_gmt' => '2026-13-01 10:00:00' ) )
	);
	assertSame( 422, $gmt['status'] );
	assertTrue( isset( $gmt['error']['errors']['post_date_gmt'] ) );
	assertSame( '2020-01-01 00:00:00', ( new Posts() )->get( 101 )['post_date'] );
} );

test( '只提交一侧日期时按 WordPress 站点时区换算另一侧，不依赖服务器时区', function (): void {
	$database = postActionFixture( array( 7 => array( 'editor' ) ) );
	$original = date_default_timezone_get();
	// 服务器时区故意与站点时区不同，验证换算只取站点 option。
	date_default_timezone_set( 'America/New_York' );
	update_option( 'timezone_string', 'Asia/Shanghai' );
	SiteOptions::reset();

	try {
		$local = postAction(
			$database,
			'/api/action/post/insert',
			7,
			array( 'post' => array( 'post_title' => 'Local', 'post_date' => '2030-06-01 08:00:00' ) )
		);
		assertSame( 200, $local['status'] );
		$localPost = ( new Posts() )->get( (int) $local['data']['ID'] );
		assertSame( '2030-06-01 00:00:00', $localPost['post_date_gmt'] );

		$gmt = postAction(
			$database,
			'/api/action/post/insert',
			7,
			array( 'post' => array( 'post_title' => 'Gmt', 'post_date_gmt' => '2030-06-01 00:00:00' ) )
		);
		assertSame( 200, $gmt['status'] );
		$gmtPost = ( new Posts() )->get( (int) $gmt['data']['ID'] );
		assertSame( '2030-06-01 08:00:00', $gmtPost['post_date'] );

		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 5.5 );
		SiteOptions::reset();
		$offset = postAction(
			$database,
			'/api/action/post/insert',
			7,
			array( 'post' => array( 'post_title' => 'Offset', 'post_date' => '2030-06-01 13:30:00' ) )
		);
		assertSame( 200, $offset['status'] );
		assertSame( '2030-06-01 08:00:00', ( new Posts() )->get( (int) $offset['data']['ID'] )['post_date_gmt'] );
	} finally {
		date_default_timezone_set( $original );
		SiteOptions::reset();
	}
} );

test( '草稿经 update-status 发布时发布日期刷新为当前时刻', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'editor' ) ),
		array(
			array(
				'ID'            => 101,
				'post_title'    => 'Old Draft',
				'post_author'   => 7,
				'post_status'   => 'draft',
				'post_date'     => '2020-01-01 10:00:00',
				'post_date_gmt' => '2020-01-01 02:00:00',
				'post_type'     => 'post',
			),
		)
	);

	$body = postAction(
		$database,
		'/api/action/post/update-status',
		7,
		array( 'post' => array( 'ID' => '101', 'post_status' => 'publish' ) )
	);
	assertSame( 200, $body['status'] );
	$post = ( new Posts() )->get( 101 );
	assertSame( 'publish', $post['post_status'] );
	assertTrue( abs( strtotime( (string) $post['post_date'] . ' UTC' ) - time() ) <= 2, '发布日期应取发布时刻' );
	assertTrue( abs( strtotime( (string) $post['post_date_gmt'] . ' UTC' ) - time() ) <= 2, 'GMT 发布日期应取发布时刻' );
} );

test( '待审文章经 insert 发布时刷新发布日期，显式日期优先', function (): void {
	$seed = array(
		'post_author'   => 7,
		'post_status'   => 'pending',
		'post_date'     => '2020-01-01 10:00:00',
		'post_date_gmt' => '2020-01-01 02:00:00',
		'post_type'     => 'post',
	);
	$database = postActionFixture(
		array( 7 => array( 'editor' ) ),
		array(
			array_merge( array( 'ID' => 101, 'post_title' => 'Pending One' ), $seed ),
			array_merge( array( 'ID' => 102, 'post_title' => 'Pending Two' ), $seed ),
		)
	);

	$published = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array( 'post' => array( 'ID' => '101', 'post_status' => 'publish' ) )
	);
	assertSame( 200, $published['status'] );
	$first = ( new Posts() )->get( 101 );
	assertTrue( abs( strtotime( (string) $first['post_date'] . ' UTC' ) - time() ) <= 2 );

	$dated = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array(
				'ID'          => '102',
				'post_status' => 'publish',
				'post_date'   => '2030-05-01 09:00:00',
			),
		)
	);
	assertSame( 200, $dated['status'] );
	$second = ( new Posts() )->get( 102 );
	assertSame( '2030-05-01 09:00:00', $second['post_date'] );
	assertSame( '2030-05-01 09:00:00', $second['post_date_gmt'] );
} );

test( '已发布文章再改状态或正文不刷新发布日期', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'editor' ) ),
		array(
			array(
				'ID'            => 101,
				'post_title'    => 'Live',
				'post_author'   => 7,
				'post_status'   => 'publish',
				'post_date'     => '2020-01-01 10:00:00',
				'post_date_gmt' => '2020-01-01 02:00:00',
				'post_type'     => 'post',
			),
		)
	);

	$private = postAction(
		$database,
		'/api/action/post/update-status',
		7,
		array( 'post' => array( 'ID' => '101', 'post_status' => 'private' ) )
	);
	assertSame( 200, $private['status'] );
	assertSame( '2020-01-01 10:00:00', ( new Posts() )->get( 101 )['post_date'] );

	$edited = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array( 'post' => array( 'ID' => '101', 'post_title' => 'Updated', 'post_status' => 'publish' ) )
	);
	assertSame( 200, $edited['status'] );
	assertSame( '2020-01-01 10:00:00', ( new Posts() )->get( 101 )['post_date'] );
} );

test( '修订恢复保留原文发布日期', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array(
			array(
				'ID'            => 101,
				'post_title'    => 'Live',
				'post_author'   => 7,
				'post_status'   => 'publish',
				'post_date'     => '2020-01-01 10:00:00',
				'post_date_gmt' => '2020-01-01 02:00:00',
				'post_type'     => 'post',
			),
		)
	);

	$created    = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed' ) ) );
	$revisionId = (int) $created['data']['ID'];
	$review     = postAction( $database, '/api/action/post/update-status', 8, array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'publish' ) ) );

	assertSame( 200, $review['status'] );
	$source = ( new Posts() )->get( 101 );
	assertSame( 'Changed', $source['post_title'] );
	assertSame( '2020-01-01 10:00:00', $source['post_date'] );
} );

test( '首次发布刷新发布日期按站点时区生成，不依赖服务器时区', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'editor' ) ),
		array(
			array(
				'ID'            => 101,
				'post_title'    => 'Old Draft',
				'post_author'   => 7,
				'post_status'   => 'draft',
				'post_date'     => '2020-01-01 10:00:00',
				'post_date_gmt' => '2020-01-01 02:00:00',
				'post_type'     => 'post',
			),
		)
	);
	$original = date_default_timezone_get();
	date_default_timezone_set( 'America/New_York' );
	update_option( 'timezone_string', 'Asia/Shanghai' );
	SiteOptions::reset();

	try {
		$body = postAction( $database, '/api/action/post/update-status', 7, array( 'post' => array( 'ID' => '101', 'post_status' => 'publish' ) ) );
		assertSame( 200, $body['status'] );
		$post = ( new Posts() )->get( 101 );
		assertTrue( abs( strtotime( (string) $post['post_date'] . ' Asia/Shanghai' ) - time() ) <= 2 );
		assertTrue( abs( strtotime( (string) $post['post_date_gmt'] . ' UTC' ) - time() ) <= 2 );
		assertSame( gmdate( 'Y-m-d H:i:s', strtotime( (string) $post['post_date'] . ' Asia/Shanghai' ) ), $post['post_date_gmt'] );
	} finally {
		date_default_timezone_set( $original );
		SiteOptions::reset();
	}
} );
