<?php
declare( strict_types=1 );

use App\DB\LoggedMedoo;
use App\DB\Table\Posts;
use App\DB\Table\Wpdb;
use App\Service\PostService;
use App\Service\PostWriteData;
use App\SiteOptions;

/**
 * 主表与附属数据的事务原子性：用内存库和 SQLite 触发器在 meta / term / 副本删除阶段制造失败，
 * 验证回滚后不留主表已改、附属半写入的半成品，且 worker 复用连接时事务深度归零。
 */

/** 建独立内存库并启用与生产一致的 PDO 异常模式。 */
function transactionFixture(): Wpdb {
	resetCacheState();
	SiteOptions::reset();
	$medoo = new LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'prefix'   => 'wp_',
			'logging'  => false,
			'error'    => PDO::ERRMODE_EXCEPTION,
		)
	);
	$wpdb            = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	$GLOBALS['wpdb'] = $wpdb;

	$medoo->exec( 'CREATE TABLE wp_posts (
		ID INTEGER PRIMARY KEY,
		post_author INTEGER DEFAULT 0,
		post_date TEXT DEFAULT "",
		post_date_gmt TEXT DEFAULT "",
		post_content TEXT DEFAULT "",
		post_title TEXT DEFAULT "",
		post_excerpt TEXT DEFAULT "",
		post_status TEXT DEFAULT "publish",
		comment_status TEXT DEFAULT "open",
		ping_status TEXT DEFAULT "open",
		post_password TEXT DEFAULT "",
		post_name TEXT DEFAULT "",
		to_ping TEXT DEFAULT "",
		pinged TEXT DEFAULT "",
		post_modified TEXT DEFAULT "",
		post_modified_gmt TEXT DEFAULT "",
		post_content_filtered TEXT DEFAULT "",
		post_parent INTEGER DEFAULT 0,
		guid TEXT DEFAULT "",
		menu_order INTEGER DEFAULT 0,
		post_type TEXT DEFAULT "post",
		post_mime_type TEXT DEFAULT "",
		comment_count INTEGER DEFAULT 0
	)' );
	$medoo->exec( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_terms ( term_id INTEGER PRIMARY KEY, name TEXT, slug TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_term_taxonomy (
		term_taxonomy_id INTEGER PRIMARY KEY,
		term_id INTEGER,
		taxonomy TEXT,
		description TEXT DEFAULT "",
		parent INTEGER DEFAULT 0,
		count INTEGER DEFAULT 0
	)' );
	$medoo->exec( 'CREATE TABLE wp_term_relationships (
		object_id INTEGER,
		term_taxonomy_id INTEGER,
		PRIMARY KEY ( object_id, term_taxonomy_id )
	)' );
	$medoo->exec( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT, option_value TEXT, autoload TEXT )' );
	createPostRelatedTables( $medoo );

	return $wpdb;
}

test( '事务提交返回闭包值，回滚重抛异常并复位深度', function (): void {
	$medoo = transactionFixture()->medoo();

	$result = $medoo->transaction(
		static function () use ( $medoo ): int {
			assertTrue( $medoo->inTransaction() );
			return 42;
		}
	);
	assertSame( 42, $result );
	assertFalse( $medoo->inTransaction() );

	assertThrows(
		RuntimeException::class,
		static function () use ( $medoo ): void {
			$medoo->transaction(
				static function (): void {
					throw new RuntimeException( '写失败' );
				}
			);
		}
	);
	assertFalse( $medoo->inTransaction(), '异常后深度必须归零，避免污染后续请求' );
	assertSame( 7, $medoo->transaction( static fn (): int => 7 ), '同连接可继续开启新事务' );
} );

test( '嵌套事务加入外层，内层异常回滚全部写入', function (): void {
	$wpdb  = transactionFixture();
	$medoo = $wpdb->medoo();
	$posts = new Posts();

	assertThrows(
		RuntimeException::class,
		static function () use ( $medoo, $posts ): void {
			$medoo->transaction(
				static function () use ( $medoo, $posts ): void {
					$posts->insert( array( 'post_title' => '外层' ) );
					$medoo->transaction(
						static function () use ( $medoo, $posts ): void {
							assertTrue( $medoo->inTransaction() );
							$posts->insert( array( 'post_title' => '内层' ) );
							throw new RuntimeException( '内层失败' );
						}
					);
				}
			);
		}
	);
	assertSame( 0, $posts->count(), '内层异常应回滚外层事务中的写入' );
	assertFalse( $medoo->inTransaction() );
} );

test( '新建文章时 meta 写入失败回滚主表', function (): void {
	$wpdb  = transactionFixture();
	$medoo = $wpdb->medoo();
	$medoo->exec( "CREATE TRIGGER fail_meta BEFORE INSERT ON wp_postmeta BEGIN SELECT RAISE(ABORT, 'meta failed'); END" );

	$service = new PostService();
	assertThrows(
		PDOException::class,
		static function () use ( $service ): void {
			$service->create(
				PostWriteData::createFromFields(
					array(
						'post_title' => '标题',
						'meta'       => array( 'color' => 'red' ),
					)
				)
			);
		}
	);
	assertSame( 0, ( new Posts() )->count(), 'meta 失败后 posts 不应留下新行' );
	assertFalse( $medoo->inTransaction() );
} );

test( '更新文章时 term 关联写入失败回滚主表标题', function (): void {
	$wpdb  = transactionFixture();
	$medoo = $wpdb->medoo();
	$posts = new Posts();
	$id    = $posts->insert( array( 'post_title' => '原标题' ) );
	$medoo->exec( "CREATE TRIGGER fail_rel BEFORE INSERT ON wp_term_relationships BEGIN SELECT RAISE(ABORT, 'term failed'); END" );

	$service = new PostService();
	assertThrows(
		PDOException::class,
		static function () use ( $service, $id ): void {
			$service->update(
				$id,
				PostWriteData::createFromFields(
					array(
						'post_title' => '新标题',
						'term_ids'   => array( 1 ),
					)
				)
			);
		}
	);
	assertSame( '原标题', $posts->get( $id )['post_title'], 'term 失败后主表标题应回滚' );
	assertFalse( $medoo->inTransaction() );
} );

test( '恢复副本时删除副本失败回滚原文恢复', function (): void {
	$wpdb  = transactionFixture();
	$medoo = $wpdb->medoo();
	$posts = new Posts();
	$id    = $posts->insert( array( 'post_title' => '原文标题', 'post_status' => 'publish' ) );

	$service    = new PostService();
	$revisionId = $service->saveRevision(
		$id,
		PostWriteData::createFromFields( array( 'post_title' => '副本标题' ) )
	);
	$medoo->exec( "CREATE TRIGGER fail_rev_delete BEFORE DELETE ON wp_posts WHEN OLD.post_type = 'revision' BEGIN SELECT RAISE(ABORT, 'delete failed'); END" );

	assertThrows(
		PDOException::class,
		static function () use ( $service, $revisionId ): void {
			$service->restoreRevision( $revisionId, 'publish' );
		}
	);
	assertSame( '原文标题', $posts->get( $id )['post_title'], '副本删除失败时原文不应已被改写' );
	assertTrue( $posts->get( $revisionId ) !== null, '副本也不应被删掉' );
	assertFalse( $medoo->inTransaction() );
} );
