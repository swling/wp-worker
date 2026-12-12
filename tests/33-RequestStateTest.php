<?php
declare( strict_types=1 );

use App\Cache\ObjectCache;
use App\Cache\QueryCache;
use App\Cache\RequestState;
use App\DB\RequestRowCache;
use App\Logging\Logger;

/**
 * 请求级缓存集中清理：RequestState::reset() 一处收拢 locale、查询统计、
 * 运行时缓存与行缓存，避免清理点散落在请求链路多处。状态表、内容声明存英文
 * 原文、属进程级缓存，不在此清理。
 */

test( 'RequestState::reset() 清空语言、运行时缓存与行缓存', static function (): void {
	$wanted = 'en_US';
	$locale = static function () use ( &$wanted ): string {
		return $wanted;
	};
	add_filter( 'wkr_locale', $locale );
	wkr_locale_reset();
	assertSame( 'en_US', wkr_locale(), '语言缓存已污染' );

	ObjectCache::setRuntime( 4242, 'probe', 'dirty' );
	$found = false;
	assertSame( 'dirty', ObjectCache::getRuntime( 4242, 'probe', $found ) );
	assertTrue( $found, '运行时缓存已污染' );

	$key = RequestRowCache::key( 'row', array( 'ID' => 4242 ), null );
	RequestRowCache::set( 'posts', $key, array( 'ID' => 4242 ), array( 4242 ), array() );
	assertSame( array( 'ID' => 4242 ), RequestRowCache::get( 'posts', $key )['result'], '行缓存已污染' );

	try {
		// 改 filter 目标值但不清缓存，语言应仍读旧值。
		$wanted = 'en_GB';
		assertSame( 'en_US', wkr_locale(), '未 reset 时语言仍读缓存' );

		RequestState::reset();

		assertSame( 'en_GB', wkr_locale(), '语言缓存被清，按新 filter 重新解析' );
		assertSame( false, ObjectCache::getRuntime( 4242, 'probe', $found ), '运行时缓存被清' );
		assertFalse( $found );
		assertSame( null, RequestRowCache::get( 'posts', $key ), '行缓存被清' );
	} finally {
		remove_filter( 'wkr_locale', $locale );
		RequestState::reset();
		wkr_locale_reset();
	}
} );

test( 'RequestState::reset() 重置查询统计到初始值', static function (): void {
	// 空 tables 走 skipped 分支，不依赖持久化后端即可污染统计。
	( new QueryCache() )->getOrLoad( array(), 'probe', array(), null, static fn (): array => array() );
	assertSame( array( 'cache' => 'skipped' ), QueryCache::meta(), '统计已被查询污染' );

	RequestState::reset();

	assertSame( array( 'cache' => 'none' ), QueryCache::meta(), '统计被集中清理重置' );
} );

test( 'RequestState::reset() 清空跨请求的日志上下文', static function (): void {
	// Logger::$context 是跨请求常驻的私有静态态，setRequest() 之前触发错误会带上上一请求的客户端信息，
	// 故纳入集中清理。用反射读写，避免依赖真实 Request 与落盘。
	$context = ( new ReflectionClass( Logger::class ) )->getProperty( 'context' );
	$context->setValue( null, 'Request from 203.0.113.9. @old' );

	RequestState::reset();

	assertSame( '', $context->getValue(), '日志上下文被集中清理重置' );
} );
