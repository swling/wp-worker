<?php
declare( strict_types=1 );

use App\DB\Table\PostMeta;
use App\DB\Table\Posts;
use App\DB\Table\TermRelationships;
use App\DB\Table\TermTaxonomy;
use App\Service\PostService;
use App\Service\PostWriteData;
use App\Service\ServiceException;
use App\Service\TermService;

/**
 * 文章更新校验与并发一致性：空标题、过期快照条件更新、副本派生加锁与草稿竞态处理。
 */

test( '更新提交空标题返回 422，原文不被改动', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);

	$body = postAction(
		$database,
		'/api/action/post/insert',
		7,
		array( 'post' => array( 'ID' => '101', 'post_title' => '   ' ) )
	);

	assertSame( 422, $body['status'] );
	assertTrue( isset( $body['error']['errors']['post_title'] ) );
	assertSame( 'Live', ( new Posts() )->get( 101 )['post_title'] );
} );

test( '读取快照后文章被他人改动，按旧快照更新抛 409 且不覆盖新值', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'editor' ) ),
		array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
	);
	$posts   = new Posts();
	$service = new PostService();
	$stale   = $posts->get( 101 );

	// 另一请求先把状态改为 pending，再拿旧快照提交更新。
	$service->update( 101, PostWriteData::createFromFields( array( 'post_status' => 'pending' ) ), $stale );
	assertThrows(
		ServiceException::class,
		static function () use ( $service, $stale ): void {
			$service->update( 101, PostWriteData::createFromFields( array( 'post_title' => 'Stale Write' ) ), $stale );
		}
	);
	assertSame( 'pending', $posts->get( 101 )['post_status'], '他人写入的状态不应被旧快照覆盖' );
	assertSame( 'Live', $posts->get( 101 )['post_title'] );

	try {
		$service->update( 101, PostWriteData::createFromFields( array( 'post_title' => 'Stale Write' ) ), $stale );
		assertTrue( false, '应抛出 post_changed' );
	} catch ( ServiceException $e ) {
		assertSame( 'post_changed', $e->errorCode );
		assertSame( 409, $e->status );
	}
} );

test( '同快照重复更新不误报并发冲突', function (): void {
	postActionFixture( array() );
	$posts   = new Posts();
	$id      = $posts->insert( array( 'post_title' => 'Same', 'post_status' => 'draft' ) );
	$service = new PostService();
	$service->update( $id, PostWriteData::createFromFields( array( 'post_title' => 'Same' ) ), $posts->get( $id ) );
	$before = $posts->get( $id );

	$service->update( $id, PostWriteData::createFromFields( array( 'post_title' => 'Same' ) ), $before );
	assertSame( 'Same', $posts->get( $id )['post_title'] );
} );

test( '带守卫条件更新仍保留钩子写前写后整行与精确缓存失效口径', function (): void {
	postActionFixture( array() );
	$posts   = new Posts();
	$id      = $posts->insert( array( 'post_title' => 'Before', 'post_status' => 'draft' ) );
	$before  = $posts->get( $id );
	$calls   = array();
	$beforeCb = static function ( array $data, array $where, mixed $oldRow ) use ( &$calls ): void {
		$calls[] = array( 'before', $where, $oldRow );
	};
	$afterCb = static function ( array $where, array $data, int $affected, mixed $oldRow, mixed $newRow ) use ( &$calls ): void {
		$calls[] = array( 'after', $where, $oldRow, $newRow );
	};

	add_action( 'wkr_before_post_update', $beforeCb, 10, 3 );
	add_action( 'wkr_after_post_updated', $afterCb, 10, 5 );
	try {
		( new PostService() )->update( $id, PostWriteData::createFromFields( array( 'post_title' => 'After' ) ), $before );
	} finally {
		remove_action( 'wkr_before_post_update', $beforeCb, 10 );
		remove_action( 'wkr_after_post_updated', $afterCb, 10 );
	}

	assertSame( 2, count( $calls ) );
	assertSame( array( 'ID' => $id ), $calls[0][1], '守卫条件不进入钩子 where' );
	assertSame( 'Before', $calls[0][2]['post_title'], 'before 仍拿到写前整行' );
	assertSame( 'Before', $calls[1][2]['post_title'] );
	assertSame( 'After', $calls[1][3]['post_title'] );
} );

test( '派生副本时对原文的加行锁不触发 update 钩子也不改动原文', function (): void {
	postActionFixture( array() );
	$posts   = new Posts();
	$id      = $posts->insert( array( 'post_title' => 'Live', 'post_status' => 'publish' ) );
	$before  = $posts->get( $id );
	$updates = array();
	$cb      = static function ( array $data, array $where ) use ( &$updates, $id ): void {
		if ( (int) ( $where['ID'] ?? 0 ) === $id ) {
			$updates[] = $data;
		}
	};

	add_action( 'wkr_before_post_update', $cb, 10, 2 );
	try {
		$revisionId = ( new PostService() )->saveRevision(
			$id,
			PostWriteData::createFromFields( array( 'post_title' => 'Changed' ) ),
			$before
		);
	} finally {
		remove_action( 'wkr_before_post_update', $cb, 10 );
	}

	assertSame( array(), $updates, '行锁语句不应触发文章的 update 钩子' );
	assertSame( 'Live', $posts->get( $id )['post_title'] );
	assertSame( 'Changed', $posts->get( $revisionId )['post_title'] );
} );

test( '接管过期草稿时首篇被抢先接管则新建一篇草稿', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'author' ) ),
		array(
			array( 'ID' => 201, 'post_title' => 'Auto-draft', 'post_author' => 8, 'post_status' => 'auto-draft', 'post_modified' => date( 'Y-m-d H:i:s', time() - 90000 ), 'post_type' => 'post' ),
			array( 'ID' => 202, 'post_title' => 'Auto-draft', 'post_author' => 8, 'post_status' => 'auto-draft', 'post_modified' => date( 'Y-m-d H:i:s', time() - 90000 ), 'post_type' => 'post' ),
		)
	);
	$cb = static function ( array $data, array $where ): void {
		if ( (int) ( $where['ID'] ?? 0 ) === 201 ) {
			// 模拟另一请求抢先接管了第一篇草稿。
			$GLOBALS['wpdb']->medoo()->update(
				'posts',
				array( 'post_author' => 9, 'post_modified' => date( 'Y-m-d H:i:s' ) ),
				array( 'ID' => 201 )
			);
		}
	};

	add_action( 'wkr_before_post_update', $cb, 10, 2 );
	try {
		$draftId = ( new PostService() )->getDraft( 7, 'post' );
	} finally {
		remove_action( 'wkr_before_post_update', $cb, 10 );
	}

	assertSame( 9, ( new Posts() )->get( 201 )['post_author'], '不应改掉抢先接管者的归属' );
	assertSame( 8, ( new Posts() )->get( 202 )['post_author'], '未被抢的草稿保持原归属' );
	assertTrue( $draftId > 202, '抢不到时新建草稿，不共享他人草稿' );
	assertSame( 7, ( new Posts() )->get( $draftId )['post_author'] );
	assertSame( 200, queryAction( $database, '/api/query/post/edit', 7, array( 'id' => (string) $draftId ) )['status'] );
} );

test( '接管过期草稿时一并清掉旧归属的 meta 与分类关联', function (): void {
	$database = postActionFixture(
		array( 7 => array( 'author' ), 8 => array( 'author' ) ),
		array(
			array(
				'ID'            => 201,
				'post_title'    => 'Auto-draft',
				'post_author'   => 8,
				'post_status'   => 'auto-draft',
				'post_modified' => date( 'Y-m-d H:i:s', time() - 90000 ),
				'post_type'     => 'post',
			),
		)
	);
	update_post_meta( 201, 'views', 3 );
	$termTaxonomyId = (int) ( new TermService() )->create( array( 'taxonomy' => 'post_tag', 'name' => 'Old Tag' ) );
	( new TermRelationships() )->insert( array( 'object_id' => 201, 'term_taxonomy_id' => $termTaxonomyId ) );
	( new TermTaxonomy() )->update( array( 'count' => 1 ), array( 'term_taxonomy_id' => $termTaxonomyId ) );

	$draftId = ( new PostService() )->getDraft( 7, 'post' );
	assertSame( 201, $draftId );
	assertSame( 7, ( new Posts() )->get( 201 )['post_author'] );
	assertSame( null, ( new PostMeta() )->getValue( 201, 'views' ), '旧归属 meta 已清空' );
	assertSame( array(), ( new TermRelationships() )->select( array( 'object_id' => 201 ) ), '旧归属分类关联已清空' );
	assertSame( 0, (int) ( new TermTaxonomy() )->get( $termTaxonomyId )['count'], '分类项计数同步归零' );
} );
