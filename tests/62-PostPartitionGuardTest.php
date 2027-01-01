<?php
declare( strict_types=1 );

use App\DB\Table\Posts;
use App\DB\Table\PostMeta;
use App\DB\Table\TermRelationships;
use App\DB\Table\TermTaxonomy;
use App\Service\TermService;
use App\Service\PostService;

/**
 * 文章写接口的 term / meta 分区约束：分类法归属与内部 meta 键保护。
 */

test( 'term 分区拒绝未绑定当前内容类型的分类法，且不创建分类项', function (): void {
	$database = postActionFixture( array( 7 => array( 'editor' ) ) );

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'post_title' => 'Wrong Taxonomy' ),
			'term' => array( 'genre' => array( 'Rock' ) ),
		)
	);

	assertSame( 422, $body['status'] );
	assertSame( 'validation_failed', $body['error']['code'] );
	assertSame( 0, ( new Posts() )->count(), '校验失败不应留下主表行' );
	assertSame( 0, ( new TermTaxonomy() )->count(), '不应凭空创建未绑定分类法的分类项' );
} );

test( '匿名投稿支持已绑定分类与业务 meta，内部键仍被忽略', function (): void {
	$database = postActionFixture( array() );

	$term = postAction(
		$database,
		'/api/action/post/insert',
		null,
		array(
			'post' => array( 'post_title' => 'Anon Term' ),
			'term' => array( 'post_tag' => array( 'News' ) ),
		)
	);
	assertSame( 200, $term['status'] );
	assertSame( 1, ( new TermTaxonomy() )->count(), '匿名可创建已绑定分类项' );
	assertSame( 1, count( ( new TermRelationships() )->select( array( 'object_id' => (int) $term['data']['ID'] ) ) ) );

	$meta = postAction(
		$database,
		'/api/action/post/insert',
		null,
		array(
			'post' => array( 'post_title' => 'Anon Meta' ),
			'meta' => array(
				'views'         => 5,
				'_thumbnail_id' => 99,
				'wnd_meta'      => array( '_thumbnail_id' => 99 ),
			),
		)
	);
	assertSame( 200, $meta['status'] );
	assertSame( '5', ( new PostMeta() )->getValue( (int) $meta['data']['ID'], 'views' ) );
	assertSame( null, ( new PostMeta() )->getValue( (int) $meta['data']['ID'], '_thumbnail_id' ) );
	assertSame( null, ( new PostMeta() )->getValue( (int) $meta['data']['ID'], 'wnd_meta' ) );

	$wrong = postAction(
		$database,
		'/api/action/post/insert',
		null,
		array(
			'post' => array( 'post_title' => 'Anon Wrong Taxonomy' ),
			'term' => array( 'genre' => array( 'Rock' ) ),
		)
	);
	assertSame( 422, $wrong['status'], '匿名同样受分类法归属约束' );
	assertSame( 1, ( new TermTaxonomy() )->count(), '未绑定分类法不创建分类项' );
} );

test( '受保护 meta 键被静默忽略，不覆盖内部 wnd_meta 与下划线键', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Original', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	wkr_update_post_meta( 101, '_thumbnail_id', 55 );

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'ID' => 101, 'post_title' => 'Updated' ),
			'meta' => array(
				'views'          => 9,
				'_thumbnail_id'  => 999,
				'wnd_meta'       => array( '_thumbnail_id' => 999 ),
				'_private_field' => 'bad',
				''               => 'empty key',
			),
		)
	);

	assertSame( 200, $body['status'] );
	assertSame( '9', ( new PostMeta() )->getValue( 101, 'views' ) );
	assertSame( 55, wkr_get_post_meta( 101, '_thumbnail_id' ), '内部缩略图归属不被覆盖' );
	assertSame( null, ( new PostMeta() )->getValue( 101, '_private_field' ) );
	assertSame( 0, ( new PostMeta() )->row->count( array( 'post_id' => 101, 'meta_key' => '' ) ), '空键不落库，与整组替换口径一致' );
} );

test( '编辑 revision 时的分类法归属按原文类型裁决', function (): void {
	$database   = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$categoryId = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'ID' => 101, 'post_title' => 'Changed' ),
			'term' => array( 'category' => array( $categoryId ) ),
		)
	);
	assertSame( 200, $created['status'] );
	$revisionId = (int) $created['data']['ID'];
	assertSame( 'revision', ( new Posts() )->get( $revisionId )['post_type'] );
	assertSame( 1, count( ( new TermRelationships() )->select( array( 'object_id' => $revisionId ) ) ) );

	$wrong = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'ID' => (string) $revisionId, 'post_title' => 'Again' ),
			'term' => array( 'genre' => array( 'Rock' ) ),
		)
	);
	assertSame( 422, $wrong['status'], 'revision 沿用原文 post 的分类法绑定' );

	// 副本自身写入的内部键随审核恢复同步到原文。
	wkr_update_post_meta( $revisionId, '_thumbnail_id', 777 );
	$approved = postAction(
		$database,
		'/api/action/post/update-status',
		8,
		array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'publish' ) )
	);
	assertSame( 200, $approved['status'] );
	assertSame( 777, wkr_get_post_meta( 101, '_thumbnail_id' ), '副本内部键随恢复同步' );
	assertSame( 0, ( new PostService() )->findLatestRevisionId( 101 ) );
} );
