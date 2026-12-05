<?php
declare( strict_types=1 );

/**
 * 独立进程探针：锁定注册表会永久影响当前进程，单独跑避免污染其它用例。
 */
require_once $argv[1] . '/bootstrap.php';

$called   = false;
$callback = static function () use ( &$called ): void {
	$called = true;
};

add_action( 'test.lock', $callback, 10, 1 );

\App\Hook\Registry::lock();

try {
	add_filter( 'test.lock', $callback );
	$add = 'allowed';
} catch ( LogicException $e ) {
	$add = 'blocked';
}

try {
	remove_action( 'test.lock', $callback );
	$remove = 'allowed';
} catch ( LogicException $e ) {
	$remove = 'blocked';
}

do_action( 'test.lock' );

echo json_encode(
	array( 'add' => $add, 'remove' => $remove, 'action' => $called ? 'called' : 'missing' )
);
