<?php
declare( strict_types=1 );

use App\DB\Table\PostMeta;
use App\DB\Table\Posts;
use App\DB\Table\TermRelationships;
use App\Service\PostService;
use App\Service\PostWriteData;
use App\Service\TermService;

/**
 * 修订恢复中 meta 与 term 的整组替换语义：两者都以副本为准，
 * 原文多余的键（含内部键）被清除，副本写入的值一并恢复。
 */

test( '恢复副本时 meta 与分类都按副本整组替换，含内部键', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_content' => 'Body', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$oldCategory = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'Old' ) );
	$newCategory = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'New' ) );
	update_post_meta( 101, 'extra', 'old' );
	update_post_meta( 101, 'obsolete', 'gone' );
	update_post_meta( 101, '_thumbnail_id', 55 );
	update_post_meta( 101, 'wnd_meta', array( '_thumbnail_id' => 55 ) );
	( new TermRelationships() )->replaceTerms( 101, array( $oldCategory ) );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array(
			'post' => array( 'ID' => '101', 'post_title' => 'Changed' ),
			'meta' => array( 'extra' => 'new' ),
			'term' => array( 'category' => array( $newCategory ) ),
		)
	);
	$revisionId = (int) $created['data']['ID'];
	// 编辑副本期间附件服务写入的新封面归属也应随审核恢复到原文。
	update_post_meta( $revisionId, '_thumbnail_id', 99 );
	update_post_meta( $revisionId, 'wnd_meta', array( '_thumbnail_id' => 99 ) );

	$review = postAction(
		$database,
		'/api/action/post/update-status',
		8,
		array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'publish' ) )
	);

	assertSame( 200, $review['status'] );
	assertSame( 'Changed', ( new Posts() )->get( 101 )['post_title'] );
	assertSame( 'new', ( new PostMeta() )->getValue( 101, 'extra' ) );
	assertSame( null, ( new PostMeta() )->getValue( 101, 'obsolete' ), '原文多余键应随副本整组替换清除' );
	assertSame( '99', get_post_meta( 101, '_thumbnail_id' ), '副本内部键一并恢复' );
	assertSame( 99, get_post_meta( 101, 'wnd_meta' )['_thumbnail_id'], '副本 wnd_meta 一并恢复' );
	$termIds = array_map( static fn ( array $row ): int => (int) $row['term_taxonomy_id'], ( new TermRelationships() )->select( array( 'object_id' => 101 ) ) );
	assertSame( array( $newCategory ), $termIds, '分类按副本整组替换' );
	assertSame( null, ( new Posts() )->get( $revisionId ) );
} );

test( '副本无 meta 与分类时恢复清空原文 meta 与分类', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$categoryId = (int) ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );
	update_post_meta( 101, 'extra', 'old' );
	update_post_meta( 101, '_thumbnail_id', 55 );
	( new TermRelationships() )->replaceTerms( 101, array( $categoryId ) );

	$created = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array( 'post' => array( 'ID' => '101', 'post_title' => 'Title Only' ) )
	);
	$revisionId = (int) $created['data']['ID'];

	$review = postAction(
		$database,
		'/api/action/post/update-status',
		8,
		array( 'post' => array( 'ID' => (string) $revisionId, 'post_status' => 'publish' ) )
	);

	assertSame( 200, $review['status'] );
	assertSame( null, ( new PostMeta() )->getValue( 101, 'extra' ) );
	assertSame( null, get_post_meta( 101, '_thumbnail_id' ) );
	assertSame( array(), ( new TermRelationships() )->select( array( 'object_id' => 101 ) ) );
} );

test( '恢复阶段清除 meta 失败时回滚原文核心列与分类', function (): void {
	$wpdb  = transactionFixture();
	$medoo = $wpdb->medoo();
	$posts = new Posts();
	$id    = $posts->insert( array( 'post_title' => '原标题', 'post_status' => 'publish' ) );
	update_post_meta( $id, 'obsolete', 'gone' );

	$service    = new PostService();
	$revisionId = $service->saveRevision(
		$id,
		PostWriteData::createFromFields( array( 'post_title' => '副本标题' ) )
	);
	$medoo->exec( "CREATE TRIGGER fail_meta_delete BEFORE DELETE ON wp_postmeta WHEN OLD.meta_key = 'obsolete' BEGIN SELECT RAISE(ABORT, 'meta delete failed'); END" );

	assertThrows(
		PDOException::class,
		static function () use ( $service, $revisionId ): void {
			$service->restoreRevision( $revisionId, 'publish' );
		}
	);
	assertSame( '原标题', $posts->get( $id )['post_title'], 'meta 删除失败后原文标题应回滚' );
	assertSame( 'gone', get_post_meta( $id, 'obsolete' ), '原文 meta 不应被清掉' );
	assertTrue( $posts->get( $revisionId ) !== null, '副本不应被删掉' );
	assertFalse( $medoo->inTransaction() );
} );
