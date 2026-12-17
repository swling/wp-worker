<?php
declare( strict_types=1 );

use App\DB\Database;
use App\Frontend\PageRouter;
use App\Http\Request;
use App\Router;

/**
 * extra 路径段：所有 API 类型都从当前主题目录加载类，核心路径不受影响。
 */

function themeApiDispatch( string $path, string $method = 'GET' ): string {
	$_SERVER['REQUEST_URI']    = $path;
	$_SERVER['REQUEST_METHOD'] = $method;
	$_GET                      = array();

	$request  = Request::fromGlobals();
	$response = ( new Router( new Database( cacheFixture() ) ) )->dispatch( $request );

	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = (string) ob_get_clean();
	error_reporting( $level );

	return $body;
}

function themeApiWithTheme( string $theme, Closure $case ): void {
	$previous = $_SERVER['WKR_THEME'] ?? null;
	$_SERVER['WKR_THEME'] = $theme;

	try {
		$case();
	} finally {
		if ( $previous === null ) {
			unset( $_SERVER['WKR_THEME'] );
		} else {
			$_SERVER['WKR_THEME'] = $previous;
		}
	}
}

$themeApiTestTheme = 'theme-api-test';
$themeApiTestRoot  = dirname( __DIR__ ) . '/themes/' . $themeApiTestTheme;
$themeApiTestFiles = array(
	'Api/Query/Ping.php' => <<<'PHP'
<?php
declare( strict_types=1 );

namespace App\Theme\Api\Query;

use App\Api\QueryApi;
use App\Http\Request;

final class Ping extends QueryApi {
	protected bool $cacheEnabled = false;

	#[\Override]
	protected function validate( Request $request ): array {
		return array();
	}

	#[\Override]
	protected function query( array $input ): array {
		return array( 'source' => 'theme-query' );
	}
}
PHP,
	'Api/Action/Ping.php' => <<<'PHP'
<?php
declare( strict_types=1 );

namespace App\Theme\Api\Action;

use App\Api\ActionApi;
use App\Http\Request;

final class Ping extends ActionApi {
	#[\Override]
	protected function validate( Request $request ): array {
		return array();
	}

	#[\Override]
	protected function execute( array $input ): mixed {
		return array( 'source' => 'theme-action' );
	}
}
PHP,
	'Api/Module/Hello.php' => <<<'PHP'
<?php
declare( strict_types=1 );

namespace App\Theme\Api\Module;

use App\Api\ModuleApiVue;

// Vue 模块基类：build 已 final，模板从平行目录 Api/ModuleVue/hello.vue 按类名读取。
final class Hello extends ModuleApiVue {}
PHP,
	'Api/ModuleVue/hello.vue' => "<div>主题新增模块</div>\n",
	'Api/Action/Common/Nested.php' => <<<'PHP'
<?php
declare( strict_types=1 );

namespace App\Theme\Api\Action\Common;

use App\Api\ActionApi;
use App\Http\Request;

final class Nested extends ActionApi {
	#[\Override]
	protected function validate( Request $request ): array {
		return array();
	}

	#[\Override]
	protected function execute( array $input ): mixed {
		return array( 'source' => 'theme-action-nested' );
	}
}
PHP,
	'Api/Module/Common/Nested.php' => <<<'PHP'
<?php
declare( strict_types=1 );

namespace App\Theme\Api\Module\Common;

use App\Api\ModuleApiVue;

// 二级目录 Vue 模块：模板落在 Api/ModuleVue/common/nested.vue，子目录随命名空间保留。
final class Nested extends ModuleApiVue {}
PHP,
	'Api/ModuleVue/common/nested.vue' => "<div>主题二级目录模块</div>\n",
);

foreach ( $themeApiTestFiles as $relative => $contents ) {
	$file = $themeApiTestRoot . '/' . $relative;
	mkdir( dirname( $file ), 0777, true );
	file_put_contents( $file, $contents );
}

register_shutdown_function( static function () use ( $themeApiTestRoot ): void {
	if ( ! is_dir( $themeApiTestRoot ) ) {
		return;
	}

	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $themeApiTestRoot, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $items as $item ) {
		if ( $item->isDir() ) {
			rmdir( $item->getPathname() );
			continue;
		}

		unlink( $item->getPathname() );
	}

	rmdir( $themeApiTestRoot );
} );

test( 'extra 段的查询接口从主题目录加载', function () use ( $themeApiTestTheme ): void {
	themeApiWithTheme( $themeApiTestTheme, static function (): void {
		$body = themeApiDispatch( '/api/extra/query/ping' );

		assertTrue( str_contains( $body, '"status":200' ) );
		assertTrue( str_contains( $body, '"source":"theme-query"' ) );
	} );
} );

test( 'extra 段的动作接口从主题目录加载', function () use ( $themeApiTestTheme ): void {
	themeApiWithTheme( $themeApiTestTheme, static function (): void {
		$body = themeApiDispatch( '/api/extra/action/ping', 'POST' );

		assertTrue( str_contains( $body, '"status":200' ) );
		assertTrue( str_contains( $body, '"source":"theme-action"' ) );
	} );
} );

test( 'extra 段的模块从主题目录加载并读取主题模板', function () use ( $themeApiTestTheme ): void {
	themeApiWithTheme( $themeApiTestTheme, static function (): void {
		$body = themeApiDispatch( '/api/extra/module/hello' );

		assertTrue( str_contains( $body, '"status":200' ) );
		assertTrue( str_contains( $body, '主题新增模块' ) );
	} );
} );

test( '主题 API 不干扰核心路径，extra 段后无类名返回 404', function () use ( $themeApiTestTheme ): void {
	themeApiWithTheme( $themeApiTestTheme, static function (): void {
		assertSame( 'Hello, worker!' . PHP_EOL, themeApiDispatch( '/api/endpoint/text' ) );

		$body = themeApiDispatch( '/api/extra/query' );

		assertTrue( str_contains( $body, '"status":404' ) );
		assertTrue( str_contains( themeApiDispatch( '/api/module/extra/hello' ), '"status":404' ) );
	} );
} );

test( '二级目录的模块类名与命名空间匹配，模板也按层级查找', function () use ( $themeApiTestTheme ): void {
	themeApiWithTheme( $themeApiTestTheme, static function (): void {
		$body = themeApiDispatch( '/api/extra/module/common/nested' );

		assertTrue( str_contains( $body, '"status":200' ) );
		assertTrue( str_contains( $body, '主题二级目录模块' ) );
	} );
} );

test( '二级目录的 action 类名与命名空间匹配', function () use ( $themeApiTestTheme ): void {
	themeApiWithTheme( $themeApiTestTheme, static function (): void {
		$body = themeApiDispatch( '/api/extra/action/common/nested', 'POST' );

		assertTrue( str_contains( $body, '"status":200' ) );
		assertTrue( str_contains( $body, '"source":"theme-action-nested"' ) );
	} );
} );
