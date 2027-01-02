<?php
declare( strict_types=1 );

use App\Service\ServiceException;
use App\Service\TermFields;

/**
 * 分类项核心字段的清洗与列宽口径：管理端分类项写入与文章编辑页保存标签（经 TermService）
 * 共用 TermFields，名称、slug 的修剪、判空与 UTF-8 字符限长在此锁定。
 */

test( '分类项名称修剪空白，空名与超 200 字符抛 422 并定位 name 字段', function (): void {
	assertSame( 'News', TermFields::sanitizeName( "  News \t" ) );
	assertSame( str_repeat( '中', 200 ), TermFields::sanitizeName( str_repeat( '中', 200 ) ) );

	foreach ( array( '', '   ', str_repeat( 'a', 201 ), str_repeat( '中', 201 ) ) as $invalid ) {
		try {
			TermFields::sanitizeName( $invalid );
			fail( '非法名称应抛 422' );
		} catch ( ServiceException $e ) {
			assertSame( 422, $e->status );
			assertSame( 'validation_failed', $e->errorCode );
			assertSame( array( 'name' ), array_keys( $e->errors ) );
		}
	}
} );

test( '分类项 slug 清洗为小写连字符，并按 200 字符截断不切碎中文', function (): void {
	assertSame( 'news-flash', TermFields::sanitizeSlug( ' News Flash! ' ) );
	assertSame( '', TermFields::sanitizeSlug( '!!!' ) );
	assertSame( str_repeat( 'a', 200 ), TermFields::sanitizeSlug( str_repeat( 'a', 260 ) ) );
	assertSame( str_repeat( '中', 200 ), TermFields::sanitizeSlug( str_repeat( '中', 205 ) ) );
	assertSame( str_repeat( '中', 196 ), TermFields::truncateSlug( str_repeat( '中', 205 ), 196 ) );
	assertSame( 'short', TermFields::truncateSlug( 'short', 200 ) );
} );

test( '显式 slug 清洗后为空抛 422 并定位 slug 字段，超长先截断', function (): void {
	assertSame( str_repeat( '中', 200 ), TermFields::requireSlug( str_repeat( '中', 202 ) ) );

	try {
		TermFields::requireSlug( '  !!! ' );
		fail( '空 slug 应抛 422' );
	} catch ( ServiceException $e ) {
		assertSame( 422, $e->status );
		assertSame( 'validation_failed', $e->errorCode );
		assertSame( array( 'slug' ), array_keys( $e->errors ) );
	}
} );
