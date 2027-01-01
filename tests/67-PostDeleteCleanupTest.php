<?php
declare( strict_types=1 );

use App\DB\Table\CommentMeta;
use App\DB\Table\Comments;
use App\DB\Table\PostMeta;
use App\DB\Table\Posts;
use App\DB\Table\TermRelationships;
use App\DB\Table\TermTaxonomy;
use App\DB\Table\WndAnalyses;
use App\DB\Table\WndAttachments;
use App\Service\PostService;

/**
 * 文章删除的全部归属数据清理与事务原子性：
 * 附件、浏览统计、评论与 commentmeta、子 revision、meta、term 关联及计数。
 */

/** 预置一篇原文与一条子副本，并为两者播种全套归属数据。 */
function postDeleteSeed( int $postId, int $revisionId ): void {
	$posts = new Posts();
	$posts->insert( array( 'ID' => $postId, 'post_title' => '原文', 'post_type' => 'post', 'post_status' => 'publish' ) );
	$posts->insert(
		array(
			'ID'          => $revisionId,
			'post_title'  => '副本',
			'post_type'   => 'revision',
			'post_parent' => $postId,
			'post_status' => 'pending',
		)
	);

	( new TermTaxonomy() )->insert( array( 'term_taxonomy_id' => 1, 'term_id' => 1, 'taxonomy' => 'post_tag', 'count' => 2 ) );

	foreach ( array( $postId, $revisionId ) as $id ) {
		update_post_meta( $id, 'views', '9' );
		wkr_update_post_meta( $id, 'file', $id + 10 );
		( new WndAttachments() )->insert(
			array(
				'ID'         => $id + 10,
				'post_id'    => $id,
				'file_path'  => 'f' . $id . '.jpg',
				'mime_type'  => 'image/jpeg',
				'meta_key'   => 'file',
			)
		);
		( new WndAnalyses() )->insert( array( 'post_id' => $id, 'last_viewed_date' => '2026-01-01' ) );
		( new Comments() )->insert( array( 'comment_ID' => $id + 20, 'comment_post_ID' => $id, 'comment_content' => 'hi' ) );
		( new CommentMeta() )->insert( array( 'comment_id' => $id + 20, 'meta_key' => 'like', 'meta_value' => '1' ) );
		( new TermRelationships() )->insert( array( 'object_id' => $id, 'term_taxonomy_id' => 1 ) );
	}
}

test( '删除原文时子 revision、附件、统计、评论与 meta、分类关联一并清理', function (): void {
	serviceFixture();
	postDeleteSeed( 101, 102 );

	$deletedAttachments = array();
	$cb                 = static function ( array $where ) use ( &$deletedAttachments ): void {
		$deletedAttachments[] = (int) ( $where['ID'] ?? 0 );
	};
	add_action( 'wkr_before_attachment_delete', $cb, 10, 1 );

	try {
		assertSame( 1, ( new PostService() )->delete( 101 ) );
	} finally {
		remove_action( 'wkr_before_attachment_delete', $cb, 10 );
	}

	assertSame( null, ( new Posts() )->get( 101 ) );
	assertSame( null, ( new Posts() )->get( 102 ), '子 revision 副本一并删除' );
	assertSame( array(), ( new PostMeta() )->row->select( array( 'post_id' => array( 101, 102 ) ) ) );
	assertSame( null, wkr_get_post_meta( 101, 'file' ), '归属 wnd_meta 子键已清理' );
	assertSame( array(), ( new WndAttachments() )->select( array( 'post_id' => array( 101, 102 ) ) ) );
	assertSame( array( 111, 112 ), $deletedAttachments, '每条附件经 Row 钩子通知存储驱动删文件' );
	assertSame( array(), ( new WndAnalyses() )->select( array( 'post_id' => array( 101, 102 ) ) ) );
	assertSame( array(), ( new Comments() )->select( array( 'comment_post_ID' => array( 101, 102 ) ) ) );
	assertSame( array(), ( new CommentMeta() )->row->select( array( 'comment_id' => array( 121, 122 ) ) ) );
	assertSame( array(), ( new TermRelationships() )->select( array( 'object_id' => array( 101, 102 ) ) ) );
	assertSame( '0', (string) ( new TermTaxonomy() )->get( 1 )['count'], 'term_taxonomy.count 随关联清空刷新' );
} );

test( '只删单条 revision 时原文与其它副本的归属数据不受影响', function (): void {
	serviceFixture();
	postDeleteSeed( 101, 102 );
	$posts = new Posts();
	$posts->insert( array( 'ID' => 103, 'post_title' => '另一副本', 'post_type' => 'revision', 'post_parent' => 101, 'post_status' => 'pending' ) );
	( new PostMeta() )->setValue( 103, 'views', '3' );

	assertSame( 1, ( new PostService() )->delete( 102 ) );

	assertSame( null, $posts->get( 102 ) );
	assertSame( array(), ( new PostMeta() )->row->select( array( 'post_id' => 102 ) ) );
	assertSame( array(), ( new WndAttachments() )->select( array( 'post_id' => 102 ) ) );
	assertSame( array(), ( new WndAnalyses() )->select( array( 'post_id' => 102 ) ) );
	assertSame( array(), ( new Comments() )->select( array( 'comment_post_ID' => 102 ) ) );
	assertSame( array(), ( new CommentMeta() )->row->select( array( 'comment_id' => 122 ) ) );
	assertSame( array(), ( new TermRelationships() )->select( array( 'object_id' => 102 ) ) );

	assertTrue( $posts->get( 101 ) !== null );
	assertTrue( $posts->get( 103 ) !== null );
	assertSame( '9', ( new PostMeta() )->getValue( 101, 'views' ) );
	assertSame( '3', ( new PostMeta() )->getValue( 103, 'views' ) );
	assertSame( '1', (string) ( new TermTaxonomy() )->get( 1 )['count'], '仅减少被删副本的关联计数' );
} );

test( '评论清理失败时回滚主表、子副本与已清的附件、统计、meta 和分类', function (): void {
	serviceFixture();
	postDeleteSeed( 101, 102 );
	$medoo = $GLOBALS['wpdb']->medoo();
	$medoo->exec( "CREATE TRIGGER fail_comment_delete BEFORE DELETE ON wp_comments BEGIN SELECT RAISE(ABORT, 'comment delete failed'); END" );

	assertThrows(
		PDOException::class,
		static fn () => ( new PostService() )->delete( 101 )
	);

	assertTrue( ( new Posts() )->get( 101 ) !== null, '原文主表应回滚' );
	assertTrue( ( new Posts() )->get( 102 ) !== null, '子副本应回滚' );
	assertSame( '9', ( new PostMeta() )->getValue( 101, 'views' ), 'meta 应回滚' );
	assertSame( 1, ( new WndAttachments() )->count( array( 'post_id' => 101 ) ), '附件记录应回滚' );
	assertSame( 1, ( new WndAnalyses() )->count( array( 'post_id' => 101 ) ), '统计行应回滚' );
	assertSame( 1, ( new Comments() )->count( array( 'comment_post_ID' => 101 ) ) );
	assertSame( 1, ( new TermRelationships() )->count( array( 'object_id' => 101 ) ), '分类关联应回滚' );
	assertSame( '2', (string) ( new TermTaxonomy() )->get( 1 )['count'], '计数应回滚' );
	assertFalse( $medoo->inTransaction() );
} );

test( '主表删除失败时回滚此前已完成的全部关联清理', function (): void {
	serviceFixture();
	postDeleteSeed( 101, 102 );
	$medoo = $GLOBALS['wpdb']->medoo();
	$medoo->exec( "CREATE TRIGGER fail_post_delete BEFORE DELETE ON wp_posts WHEN OLD.ID = 101 BEGIN SELECT RAISE(ABORT, 'post delete failed'); END" );

	assertThrows(
		PDOException::class,
		static fn () => ( new PostService() )->delete( 101 )
	);

	assertTrue( ( new Posts() )->get( 101 ) !== null );
	assertSame( '9', ( new PostMeta() )->getValue( 101, 'views' ) );
	assertSame( 1, ( new WndAttachments() )->count( array( 'post_id' => 101 ) ) );
	assertSame( 1, ( new WndAnalyses() )->count( array( 'post_id' => 101 ) ) );
	assertSame( 1, ( new Comments() )->count( array( 'comment_post_ID' => 101 ) ) );
	assertSame( 1, ( new CommentMeta() )->row->count( array( 'comment_id' => 121 ) ) );
	assertSame( 1, ( new TermRelationships() )->count( array( 'object_id' => 101 ) ) );
	assertSame( '2', (string) ( new TermTaxonomy() )->get( 1 )['count'] );
	assertFalse( $medoo->inTransaction() );
} );
