<?php
declare( strict_types=1 );

/**
 * 独立进程探针：在临时项目副本里调用 Invalidator，避免改动本地 config.php。
 */
require_once __DIR__ . '/FakeRedis.php';

if ( ! FAKE_REDIS ) {
	echo json_encode( array( 'skipped' => true ) );
	return;
}

$root = $argv[1] ?? '';
$mode = $argv[2] ?? 'ok';

require_once $root . '/bootstrap.php';

Redis::reset();

if ( $mode === 'fail' ) {
	Redis::failWhen( 'incrBy' );
}

try {
	\App\Cache\Invalidator::invalidate( 'posts' );
} catch ( Throwable $e ) {
	echo json_encode( array( 'error' => get_class( $e ) . '：' . $e->getMessage() ) );
	return;
}

echo json_encode(
	array( 'calls' => Redis::$calls, 'store' => Redis::$store ),
	JSON_UNESCAPED_UNICODE
);
