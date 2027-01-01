<?php
declare( strict_types=1 );

use App\DB\Table\Posts;
use App\DB\Table\PostMeta;
use App\DB\Table\TermRelationships;
use App\DB\Table\TermTaxonomy;
use App\Service\AttachmentService;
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

test( '匿名投稿支持已绑定分类、独立 meta 与 wnd_meta 扁平子键分区', function (): void {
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
			'post'     => array( 'post_title' => 'Anon Meta' ),
			'meta'     => array( 'views' => 5, '_wp_page_template' => 'page-custom.php' ),
			'wnd_meta' => array( 'sku' => 'A-1' ),
		)
	);
	$metaId = (int) $meta['data']['ID'];
	assertSame( 200, $meta['status'] );
	assertSame( '5', ( new PostMeta() )->getValue( $metaId, 'views' ) );
	assertSame( 'page-custom.php', ( new PostMeta() )->getValue( $metaId, '_wp_page_template' ) );
	assertSame( array( 'sku' => 'A-1' ), ( new PostMeta() )->getValue( $metaId, 'wnd_meta' ) );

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

test( 'meta 与 wnd_meta 分区各管各的：容器键与空键忽略，附件归属子键受保护', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Original', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$attachments   = new AttachmentService();
	$coverId       = $attachments->createAttachment( 'cover.jpg', 'image/jpeg', '_thumbnail_id', 101, 7 );
	$customCoverId = $attachments->createAttachment( 'custom.jpg', 'image/jpeg', 'hero_file', 101, 7 );
	wkr_update_post_meta( 101, 'sku', 'A-1' );
	wkr_update_post_meta( 101, 'note', 'keep' );

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post'     => array( 'ID' => 101, 'post_title' => 'Updated' ),
			'meta'     => array(
				'views'          => 9,
				'wnd_meta'       => array( 'sku' => 'hijack' ),
				'_thumbnail_id'  => 999,
				''               => 'empty key',
			),
			'wnd_meta' => array(
				'sku'           => 'B-2',
				'note'          => null,
				'custom_key'    => 'free',
				'_custom_flag'  => 'ok',
				'_thumbnail_id' => 999,
				'hero_file'     => null,
				''              => 'empty subkey',
			),
		)
	);

	assertSame( 200, $body['status'] );
	assertSame( '9', ( new PostMeta() )->getValue( 101, 'views' ) );
	assertSame( 'B-2', wkr_get_post_meta( 101, 'sku' ), '业务子键增量覆盖，不受 meta 分区容器键干扰' );
	assertSame( null, wkr_get_post_meta( 101, 'note' ), '业务子键值为 null 删除该子键' );
	assertSame( 'free', wkr_get_post_meta( 101, 'custom_key' ), '未提交的业务子键保留' );
	assertSame( 'ok', wkr_get_post_meta( 101, '_custom_flag' ), '下划线开头的非附件业务子键可写' );
	assertSame( $coverId, wkr_get_post_meta( 101, '_thumbnail_id' ), '缩略图归属子键不被覆盖' );
	assertSame( $customCoverId, wkr_get_post_meta( 101, 'hero_file' ), '任意 meta_key 登记的附件子键不被删除' );
	assertSame( null, ( new PostMeta() )->getValue( 101, '_thumbnail_id' ), '已登记的附件归属键在独立 meta 分区同样受保护' );
	assertSame( 0, ( new PostMeta() )->row->count( array( 'post_id' => 101, 'meta_key' => '' ) ), '空键不落库' );
} );

test( 'wnd_meta 删掉最后一个业务子键后移除整行，不影响独立 meta', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Original', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	wkr_update_post_meta( 101, 'sku', 'A-1' );
	update_post_meta( 101, 'views', '3' );

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post'     => array( 'ID' => 101, 'post_title' => 'Updated' ),
			'wnd_meta' => array( 'sku' => null ),
		)
	);

	assertSame( 200, $body['status'] );
	assertSame( null, ( new PostMeta() )->getValue( 101, 'wnd_meta' ) );
	assertSame( '3', ( new PostMeta() )->getValue( 101, 'views' ) );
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

test( 'wnd_meta 分区随待审副本提交，审核通过后按副本整组恢复到原文', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	wkr_update_post_meta( 101, 'sku', 'A-1' );
	wkr_update_post_meta( 101, 'obsolete', 'old' );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post'     => array( 'ID' => 101, 'post_title' => 'Changed' ),
			'wnd_meta' => array( 'sku' => 'B-2', 'extra' => 'new' ),
		)
	);
	assertSame( 200, $created['status'] );
	$revisionId = (int) $created['data']['ID'];
	assertSame( array( 'sku' => 'B-2', 'extra' => 'new' ), get_post_meta( $revisionId, 'wnd_meta' ), '副本按 wnd_meta 分区写入扁平子键' );

	$approved = postAction(
		$database,
		'/api/action/post/update-status',
		8,
		array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'publish' ) )
	);
	assertSame( 200, $approved['status'] );
	assertSame( array( 'sku' => 'B-2', 'extra' => 'new' ), get_post_meta( 101, 'wnd_meta' ), '审核恢复按副本整组替换原文 wnd_meta' );
	assertSame( 0, ( new PostService() )->findLatestRevisionId( 101 ) );
} );
