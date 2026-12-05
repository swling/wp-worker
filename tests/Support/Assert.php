<?php
declare( strict_types=1 );

/** 断言失败：由测试运行器统计为失败项。 */
final class TestFailure extends Exception {}

/** 环境不满足：由测试运行器统计为跳过项。 */
final class TestSkipped extends Exception {}

function fail( string $message ): never {
	throw new TestFailure( $message );
}

function skip( string $message ): never {
	throw new TestSkipped( $message );
}

function skipIfNoFakeRedis(): void {
	if ( ! FAKE_REDIS ) {
		skip( '已加载 phpredis 扩展，请用 php -n tests/run.php 运行缓存用例' );
	}
}

function assertSame( mixed $expected, mixed $actual, string $message = '' ): void {
	if ( $expected === $actual ) {
		return;
	}

	fail( $message !== '' ? $message : '期望 ' . var_export( $expected, true ) . '，实际 ' . var_export( $actual, true ) );
}

function assertNotSame( mixed $expected, mixed $actual, string $message = '' ): void {
	if ( $expected !== $actual ) {
		return;
	}

	fail( $message !== '' ? $message : '两个值不应相同：' . var_export( $actual, true ) );
}

function assertTrue( bool $value, string $message = '' ): void {
	assertSame( true, $value, $message );
}

function assertFalse( bool $value, string $message = '' ): void {
	assertSame( false, $value, $message );
}

function assertContains( mixed $needle, array $haystack, string $message = '' ): void {
	if ( in_array( $needle, $haystack, true ) ) {
		return;
	}

	fail( $message !== '' ? $message : '数组中缺少期望值：' . var_export( $needle, true ) );
}

function assertThrows( string $class, Closure $callback, string $message = '' ): void {
	try {
		$callback();
	} catch ( Throwable $e ) {
		if ( $e instanceof $class ) {
			return;
		}

		fail( $message !== '' ? $message : '期望 ' . $class . '，实际 ' . get_class( $e ) . '：' . $e->getMessage() );
	}

	fail( $message !== '' ? $message : '未抛出期望的异常 ' . $class );
}
