<?php
declare( strict_types=1 );

use App\Cache\Invalidator;
use App\Cache\GenerationKeys;

function copyTree( string $from, string $to ): void {
	mkdir( $to, 0777, true );

	foreach ( scandir( $from ) as $name ) {
		if ( $name === '.' || $name === '..' ) {
			continue;
		}

		$source = $from . '/' . $name;
		$target = $to . '/' . $name;

		if ( is_dir( $source ) ) {
			copyTree( $source, $target );
			continue;
		}

		copy( $source, $target );
	}
}

function removeTree( string $dir ): void {
	foreach ( scandir( $dir ) as $name ) {
		if ( $name === '.' || $name === '..' ) {
			continue;
		}

		$path = $dir . '/' . $name;

		if ( is_dir( $path ) ) {
			removeTree( $path );
			continue;
		}

		unlink( $path );
	}

	rmdir( $dir );
}

/**
 * @return array<string, mixed>
 */
function probeInvalidator( string $mode ): array {
	$root = sys_get_temp_dir() . '/wkr-invalidator-' . bin2hex( random_bytes( 6 ) );
	$base = dirname( __DIR__ );

	copyTree( $base . '/src', $root . '/src' );
	copy( $base . '/bootstrap.php', $root . '/bootstrap.php' );
	file_put_contents( $root . '/config.php', '<?php return ' . var_export( fixtureConfig(), true ) . ';' );

	$command = escapeshellarg( PHP_BINARY ) . ' -n '
		. escapeshellarg( __DIR__ . '/Support/invalidate-probe.php' )
		. ' ' . escapeshellarg( $root ) . ' ' . escapeshellarg( $mode );

	try {
		$output = shell_exec( $command . ' 2>&1' );
	} finally {
		removeTree( $root );
	}

	$decoded = json_decode( (string) $output, true );

	if ( ! is_array( $decoded ) ) {
		fail( '失效探针输出异常：' . (string) $output );
	}

	return $decoded;
}

test( '失效方法通过后端递增目标表代际键', function (): void {
	$result = probeInvalidator( 'ok' );

	if ( isset( $result['skipped'] ) ) {
		skip( '探针已加载 phpredis，跳过' );
	}

	assertFalse( isset( $result['error'] ), '失效方法不应抛异常' );
	assertContains( 'incrBy', $result['calls'] );

	$key = GenerationKeys::table( cacheFixture()->cachePrefix, 'posts' );
	assertSame( '1', (string) ( $result['store'][ $key ] ?? '' ), '代际键应递增为 1' );
} );

test( '后端写入失败时不抛给调用方', function (): void {
	$result = probeInvalidator( 'fail' );

	if ( isset( $result['skipped'] ) ) {
		skip( '探针已加载 phpredis，跳过' );
	}

	assertFalse( isset( $result['error'] ), '后端写入失败应只记日志' );
	assertContains( 'incrBy', $result['calls'] );
} );

test( '空表名直接拒绝', function (): void {
	assertThrows( InvalidArgumentException::class, static fn () => Invalidator::invalidate( '   ' ) );
	assertThrows( InvalidArgumentException::class, static fn () => Invalidator::getTableGeneration( '   ' ) );
} );
