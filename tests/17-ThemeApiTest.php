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

use App\Api\ModuleApi;

final class Hello extends ModuleApi {
	#[\Override]
	protected function build( array $params ): array {
		return array(
			'template' => static::renderTemplate( $params ),
			'data'     => array( 'source' => 'theme-module' ),
		);
	}
}
PHP,
	'Api/Module/Hello/view.php' => "<div>主题新增模块</div>\n",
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

use App\Api\ModuleApi;

final class Nested extends ModuleApi {
	#[\Override]
	protected function build( array $params ): array {
		return array(
			'template' => static::renderTemplate( $params ),
			'data'     => array( 'source' => 'theme-module-nested' ),
		);
	}
}
PHP,
	'Api/Module/Common/Nested/view.php' => "<div>主题二级目录模块</div>\n",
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
		assertTrue( str_contains( $body, '"source":"theme-module"' ) );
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
		assertTrue( str_contains( $body, '"source":"theme-module-nested"' ) );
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

test( '默认主题新增模块按 extra 路径加载，并声明主题脚本', function (): void {
	$body = themeApiDispatch( '/api/extra/module/demo' );

	assertTrue( str_contains( $body, '"status":200' ) );
	assertTrue( str_contains( $body, '"source":"theme-module"' ) );
	assertTrue( str_contains( $body, '"theme":"default"' ) );
	assertTrue( str_contains( $body, '/themes/default/Api/Module/Demo/script.js' ) );
	assertTrue( str_contains( $body, '主题模块' ) );
} );

test( '默认主题模块把表单数据提交给主题 action', function (): void {
	$script = (string) file_get_contents( dirname( __DIR__ ) . '/themes/default/Api/Module/Demo/script.js' );

	assertTrue( str_contains( $script, 'extra/action/demo' ) );
	assertTrue( str_contains( $script, 'message: this.message' ) );
	assertTrue( str_contains( $script, 'modules.register( {' ) );
	assertTrue( str_contains( $script, "'extra/demo'" ) === false );

	$_POST = array( 'message' => 'hello from module' );

	try {
		$body = themeApiDispatch( '/api/extra/action/demo', 'POST' );

		assertTrue( str_contains( $body, '"status":200' ) );
		assertTrue( str_contains( $body, '"source":"theme-action"' ) );
		assertTrue( str_contains( $body, '"theme":"default"' ) );
		assertTrue( str_contains( $body, '"message":"hello from module"' ) );
	} finally {
		$_POST = array();
	}
} );

test( '主题新增模块已加入后台菜单', function (): void {
	$body = frontendBody( PageRouter::ADMIN_PATH );

	assertTrue( str_contains( $body, 'extra/demo' ) );
	assertTrue( str_contains( $body, '主题示例' ) );
} );

test( 'wkr_admin_menu 钩子让主题在核心菜单后追加入口', function (): void {
	$body = frontendBody( PageRouter::ADMIN_PATH );

	assertTrue( preg_match( '/window\.WKR_ADMIN_MENU = ([^\n]+);/', $body, $matches ) === 1 );

	$menu = json_decode( $matches[1], true );

	assertTrue( is_array( $menu ) );
	assertTrue( count( $menu ) === 5 );
	assertTrue( $menu[0]['id'] === 'overview' );
	assertTrue( $menu[1]['id'] === 'posts' );
	assertTrue( $menu[2]['id'] === 'post-editor' );
	assertTrue( $menu[3]['id'] === 'permissions' );
	assertTrue( $menu[4]['id'] === 'extra/demo' );
	assertTrue( $menu[4]['label'] === '主题示例' );
} );

test( '模块路径按分段编码，extra 前缀转成 extra/module', function (): void {
	$common = (string) file_get_contents( dirname( __DIR__ ) . '/assets/wkr.js' );

	assertTrue( str_contains( $common, "split( '/' ).map" ) );
	assertTrue( str_contains( $common, "apiPath = 'extra/module/'" ) );
	assertTrue( ! str_contains( $common, "'module/' + encodeURIComponent( modulePath )" ) );
} );
