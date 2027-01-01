<?php
declare( strict_types=1 );

/**
 * 零依赖测试入口：php tests/run.php（已加载 phpredis 时用 php -n tests/run.php）。
 * 用例文件按文件名顺序加载，每个用例是一个闭包，失败不会中断后续用例。
 */

require_once __DIR__ . '/Support/FakeRedis.php';
require_once __DIR__ . '/Support/Assert.php';
require_once dirname( __DIR__ ) . '/bootstrap.php';
require_once __DIR__ . '/Support/Fixtures.php';
require_once __DIR__ . '/Support/TempTheme.php';

/** @var array<int, array{name: string, case: Closure}> */
$testCases = array();

function test( string $name, Closure $case ): void {
	global $testCases;
	$testCases[] = array( 'name' => $name, 'case' => $case );
}

foreach ( glob( __DIR__ . '/[0-9][0-9]-*Test.php' ) as $file ) {
	require_once $file;
}

$failures = array();
$skipped  = array();
$passed   = 0;

foreach ( $testCases as $item ) {
	try {
		resetCacheState();
		unset( $GLOBALS['wpdb'] );
		( $item['case'] )();
		++$passed;
		echo '[PASS] ', $item['name'], PHP_EOL;
	} catch ( TestSkipped $e ) {
		$skipped[] = array( 'name' => $item['name'], 'reason' => $e->getMessage() );
		echo '[SKIP] ', $item['name'], PHP_EOL;
	} catch ( Throwable $e ) {
		$failures[] = array( 'name' => $item['name'], 'error' => $e );
		echo '[FAIL] ', $item['name'], PHP_EOL;
	}
}

foreach ( $skipped as $item ) {
	echo 'SKIP ', $item['name'], '：', $item['reason'], PHP_EOL;
}

foreach ( $failures as $item ) {
	echo 'FAIL ', $item['name'], PHP_EOL;
	echo '  ', get_class( $item['error'] ), '：', $item['error']->getMessage(), PHP_EOL;
}

printf( "通过 %d 项，跳过 %d 项，失败 %d 项\n", $passed, count( $skipped ), count( $failures ) );

exit( $failures === array() ? 0 : 1 );
