<?php
declare( strict_types=1 );

function hookTag( string $name ): string {
	return 'test.' . $name . '.' . bin2hex( random_bytes( 4 ) );
}

function probeHookLock(): array {
	$command = escapeshellarg( PHP_BINARY ) . ' -n '
		. escapeshellarg( __DIR__ . '/Support/hook-lock-probe.php' )
		. ' ' . escapeshellarg( dirname( __DIR__ ) );

	$decoded = json_decode( (string) shell_exec( $command . ' 2>&1' ), true );

	if ( ! is_array( $decoded ) ) {
		fail( '钩子锁定探针输出异常' );
	}

	return $decoded;
}

test( 'filter 按优先级执行，acceptedArgs 限制附加参数', function (): void {
	$tag   = hookTag( 'filter' );
	$calls = array();

	$first = static function ( mixed $value, mixed $extra ) use ( &$calls ): mixed {
		$calls[] = 'first:' . $extra;
		return $value . '-first';
	};
	$second = static function ( mixed $value ) use ( &$calls ): mixed {
		$calls[] = 'second';
		return $value . '-second';
	};

	add_filter( $tag, $first, 20, 2 );
	add_filter( $tag, $second, 5, 1 );

	try {
		$result = apply_filters( $tag, 'base', 'extra' );
	} finally {
		remove_filter( $tag, $first, 20 );
		remove_filter( $tag, $second, 5 );
	}

	assertSame( array( 'second', 'first:extra' ), $calls );
	assertSame( 'base-second-first', $result );
} );

test( '按回调与优先级移除，重复移除返回 false', function (): void {
	$tag      = hookTag( 'remove' );
	$callback = static fn ( mixed $value ): mixed => $value . '-changed';

	add_filter( $tag, $callback, 15 );

	try {
		assertTrue( remove_filter( $tag, $callback, 15 ) );
		assertSame( 'base', apply_filters( $tag, 'base' ) );
		assertFalse( remove_filter( $tag, $callback, 15 ) );
	} finally {
		remove_filter( $tag, $callback, 15 );
	}
} );

test( 'action 忽略返回值，单个回调异常不影响后续回调', function (): void {
	$tag  = hookTag( 'action' );
	$calls = array();

	$bad = static function ( mixed $value ) use ( &$calls ): void {
		$calls[] = 'bad';
		throw new Exception( '测试用 action 异常' );
	};
	$good = static function ( mixed $value, mixed $extra ) use ( &$calls ): string {
		$calls[] = 'good:' . $extra;
		return 'ignored';
	};

	add_action( $tag, $bad, 5, 1 );
	add_action( $tag, $good, 10, 2 );

	try {
		do_action( $tag, 'value', 'extra' );
	} finally {
		remove_action( $tag, $bad, 5 );
		remove_action( $tag, $good, 10 );
	}

	assertSame( array( 'bad', 'good:extra' ), $calls );
} );

test( '请求开始后锁定注册，已有 action 仍可执行', function (): void {
	$result = probeHookLock();

	assertSame( 'blocked', $result['add'] ?? null );
	assertSame( 'blocked', $result['remove'] ?? null );
	assertSame( 'called', $result['action'] ?? null );
} );
