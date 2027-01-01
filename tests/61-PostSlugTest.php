<?php
declare( strict_types=1 );

use App\DB\Table\Posts;
use App\Service\PostService;
use App\Service\PostWriteData;

/**
 * slug 唯一化口径：与详情路由一致按 post_type + post_name 命名空间去重，
 * 空 slug 不覆盖旧值或回落标题，后缀与列宽不受 99 次上限约束。
 */

test( '同类型不同父级不生成重复 slug，不同类型允许同 slug', function (): void {
	serviceFixture();
	$service = new PostService();
	$posts   = new Posts();

	$parentA = $service->create( PostWriteData::createFromFields( array( 'post_title' => 'Parent A', 'post_parent' => 10 ) ) );
	$childA  = $service->create( PostWriteData::createFromFields( array( 'post_title' => 'News', 'post_parent' => $parentA ) ) );
	$childB  = $service->create( PostWriteData::createFromFields( array( 'post_title' => 'News', 'post_parent' => $parentA + 1 ) ) );

	assertSame( 'parent-a', $posts->get( $parentA )['post_name'] );
	assertSame( 'news', $posts->get( $childA )['post_name'] );
	assertSame( 'news-2', $posts->get( $childB )['post_name'], '父级不同也按类型内全局去重' );

	$page = $service->create(
		PostWriteData::createFromFields(
			array(
				'post_title' => 'News',
				'post_type'  => 'page',
			)
		)
	);
	assertSame( 'news', $posts->get( $page )['post_name'], '不同类型命名空间独立' );
} );

test( '新建时空 slug 回落标题而非随机串', function (): void {
	serviceFixture();
	$service = new PostService();
	$posts   = new Posts();

	$id = $service->create(
		PostWriteData::createFromFields(
			array(
				'post_title' => 'Hello World!',
				'post_name'  => '',
			)
		)
	);
	assertSame( 'hello-world', $posts->get( $id )['post_name'] );
} );

test( '更新传入空 slug 保留原 slug 且不触发主表写入', function (): void {
	serviceFixture();
	$service = new PostService();
	$posts   = new Posts();

	$id     = $service->create( PostWriteData::createFromFields( array( 'post_title' => 'Keep Me' ) ) );
	$before = $posts->get( $id )['post_modified'];

	$affected = $service->update( $id, PostWriteData::createFromFields( array( 'post_name' => '!!!' ) ) );
	assertSame( 0, $affected );
	assertSame( 'keep-me', $posts->get( $id )['post_name'] );
	assertSame( $before, $posts->get( $id )['post_modified'], '空 slug 不应单独刷新修改时间' );
} );

test( '冲突超过 99 次仍继续递增后缀', function (): void {
	serviceFixture();
	$service = new PostService();
	$posts   = new Posts();

	for ( $i = 0; $i < 100; ++$i ) {
		$service->create( PostWriteData::createFromFields( array( 'post_title' => 'Dup' ) ) );
	}
	$last = $service->create( PostWriteData::createFromFields( array( 'post_title' => 'Dup' ) ) );
	assertSame( 'dup-101', $posts->get( $last )['post_name'] );
} );

test( '超长标题追加后缀后不超过 post_name 列宽', function (): void {
	serviceFixture();
	$service = new PostService();
	$posts   = new Posts();

	$long   = str_repeat( 'a', 200 );
	$first  = $service->create( PostWriteData::createFromFields( array( 'post_title' => $long ) ) );
	$second = $service->create( PostWriteData::createFromFields( array( 'post_title' => $long ) ) );

	assertSame( 200, strlen( $posts->get( $first )['post_name'] ) );
	assertSame( str_repeat( 'a', 198 ) . '-2', $posts->get( $second )['post_name'] );

	$zh     = str_repeat( '中', 200 );
	$zhOne  = $service->create( PostWriteData::createFromFields( array( 'post_title' => $zh ) ) );
	$zhTwo  = $service->create( PostWriteData::createFromFields( array( 'post_title' => $zh ) ) );
	assertSame( 1, preg_match( '/^.{200}$/us', $posts->get( $zhOne )['post_name'] ), '中文按字符截断而非切坏 UTF-8' );
	assertSame( str_repeat( '中', 198 ) . '-2', $posts->get( $zhTwo )['post_name'] );
} );
