<?php
declare( strict_types=1 );

use App\Cache\Backend\CacheBackendFactory;
use App\Cache\Invalidator;
use App\DB\Loader\AnalysisLoader;
use App\DB\Loader\AttachmentLoader;
use App\DB\Loader\PostTermLoader;
use App\DB\LoggedMedoo;
use App\DB\Table\WndAnalyses;
use App\DB\Table\WndAttachments;
use App\DB\Table\Wpdb;

/**
 * 构造三个 Loader 的独立内存库并启用持久化后端。
 *
 * @return LoggedMedoo 带查询日志的数据库连接。
 */
function loaderPersistentFixture(): LoggedMedoo {
	$medoo = new LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'prefix'   => 'wp_',
			'logging'  => true,
		)
	);

	$medoo->exec( 'CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY, post_title TEXT, post_status TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_terms ( term_id INTEGER PRIMARY KEY, name TEXT, slug TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_term_taxonomy ( term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_term_relationships ( object_id INTEGER, term_taxonomy_id INTEGER )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_attachments ( ID INTEGER PRIMARY KEY, post_id INTEGER, file_path TEXT, mime_type TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_wnd_analyses ( ID INTEGER PRIMARY KEY, post_id INTEGER, total_views INTEGER )' );

	$medoo->insert( 'posts', array( 'ID' => 1, 'post_title' => 'First', 'post_status' => 'publish' ) );
	$medoo->insert( 'posts', array( 'ID' => 2, 'post_title' => 'Second', 'post_status' => 'publish' ) );
	$medoo->insert( 'terms', array( 'term_id' => 10, 'name' => 'News', 'slug' => 'news' ) );
	$medoo->insert( 'term_taxonomy', array( 'term_taxonomy_id' => 100, 'term_id' => 10, 'taxonomy' => 'category' ) );
	$medoo->insert( 'term_relationships', array( 'object_id' => 1, 'term_taxonomy_id' => 100 ) );
	$medoo->insert( 'wnd_attachments', array( 'ID' => 61, 'post_id' => 1, 'file_path' => '2026/12/30/cover.png', 'mime_type' => 'image/png' ) );
	$medoo->insert( 'wnd_analyses', array( 'ID' => 501, 'post_id' => 301, 'total_views' => 3010 ) );

	$GLOBALS['wpdb'] = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	useConfig( cacheFixture() );
	resetCacheState();

	return $medoo;
}

test( 'PostTermLoader 按三表代际持久化缓存，跨请求命中且表写入后失效', function (): void {
	$medoo   = loaderPersistentFixture();
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$loader = new PostTermLoader( $GLOBALS['wpdb'] );
		$loader->prime( array( 1, 2 ) );
		$medoo->resetLog();

		assertSame( 'News', $loader->getTerms( 1, 'category' )[0]['name'] );
		assertSame( 0, $medoo->queryCount(), '预热后单条读取命中缓存' );

		resetCacheState();
		$medoo->resetLog();
		assertSame( 'News', $loader->getTerms( 1, 'category' )[0]['name'] );
		assertSame( 0, $medoo->queryCount(), '跨请求命中持久缓存' );
		assertContains( 'get', $backend->calls );
		assertSame( array(), $loader->getTerms( 2 ), '无 term 的文章命中空数组占位' );
		assertSame( 0, $medoo->queryCount(), '空占位不再查库' );

		Invalidator::invalidate( 'terms' );
		$medoo->resetLog();
		assertSame( 'News', $loader->getTerms( 1, 'category' )[0]['name'] );
		assertSame( 1, $medoo->queryCount(), 'terms 表写入后代际变化，重新查库' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'AttachmentLoader 与 AnalysisLoader 批量预填行级持久缓存，写后精确失效', function (): void {
	$medoo   = loaderPersistentFixture();
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$attachments = new AttachmentLoader();
		$analyses    = new AnalysisLoader();
		$attachments->prime( array( 61 ) );
		assertSame( 1, count( array_keys( $backend->calls, 'setMultiple', true ) ), '附件预填一次批量写' );
		$backend->calls = array();
		$analyses->prime( array( 301 ) );
		assertSame( 1, count( array_keys( $backend->calls, 'setMultiple', true ) ), '统计预填一次批量写' );

		$medoo->resetLog();
		assertSame( '2026/12/30/cover.png', $attachments->getAttachment( 61 )['file_path'] );
		assertSame( 3010, (int) $analyses->getAnalysis( 301 )['total_views'] );
		assertSame( 0, $medoo->queryCount(), '预热后单条读取命中行级缓存' );

		resetCacheState();
		$medoo->resetLog();
		assertSame( '2026/12/30/cover.png', $attachments->getAttachment( 61 )['file_path'] );
		assertSame( 3010, (int) $analyses->getAnalysis( 301 )['total_views'] );
		assertSame( 0, $medoo->queryCount(), '跨请求命中持久行级缓存' );

		( new WndAttachments() )->delete( array( 'ID' => 61 ) );
		$medoo->resetLog();
		assertSame( null, $attachments->getAttachment( 61 ), '写后同请求也不再读到旧附件行' );
		assertSame( 1, $medoo->queryCount(), '删除后精确清除行级键' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'Row 按唯一键批量预填时同一行按主键与唯一键均可命中', function (): void {
	$medoo   = loaderPersistentFixture();
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$analyses = new WndAnalyses();
		$analyses->primeRowsByIds( 'post_id', array( 301 ) );
		$backend->calls = array();

		$medoo->resetLog();
		assertSame( 3010, (int) $analyses->getBy( 'post_id', 301 )['total_views'] );
		assertSame( 3010, (int) $analyses->get( 501 )['total_views'] );
		assertSame( 0, $medoo->queryCount(), '主键与 post_id 唯一键命中同一份行缓存' );
		assertFalse( in_array( 'getMultiple', $backend->calls, true ), '不触发 select 多行缓存' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );
