<?php
declare( strict_types=1 );

use App\Cache\Backend\CacheBackend;
use App\Cache\Backend\CacheBackendException;
use App\Cache\Backend\CacheBackendFactory;
use App\Config;
use App\DB\Database;
use App\Http\Request;
use App\Router;

/**
 * 健康检查专用假后端：ping 可返回 true / false，或抛异常。
 */
final class HealthProbeBackend implements CacheBackend {
	/** @var ?bool ping 返回值；null 表示抛异常 */
	private ?bool $pingValue;

	public function __construct( ?bool $pingValue ) {
		$this->pingValue = $pingValue;
	}

	public function get( string $name ): string|false {
		return false;
	}

	public function getMultiple( array $names ): array {
		return array();
	}

	public function set( string $name, string $payload, int $expire, ?string $condition ): bool {
		return true;
	}

	#[\Override]
	public function setMultiple( array $items, int $expire ): bool {
		return true;
	}

	public function delete( string $name ): bool {
		return true;
	}

	public function change( string $name, int $offset, bool $decrement ): int|false {
		return 0;
	}

	public function expire( string $name, int $ttl ): bool {
		return true;
	}

	public function flushByPrefix( string $prefix ): bool {
		return true;
	}

	public function ping(): bool {
		if ( $this->pingValue === null ) {
			throw new CacheBackendException( 'simulated ping failure' );
		}

		return $this->pingValue;
	}
}

/**
 * @param ?CacheBackend $backend 缓存后端，null 表示未启用
 * @return array{status: int, data: array<string, mixed>}
 */
function healthResponse( ?CacheBackend $backend ): array {
	$values                     = fixtureConfig();
	$values['db']['type']       = 'sqlite';
	$values['db']['database']   = ':memory:';
	$values['cache']['enabled'] = $backend !== null;

	$config = Config::fromArray( $values );
	useConfig( $config );
	CacheBackendFactory::setBackend( $backend );

	$_GET                      = array();
	$_SERVER['REQUEST_URI']    = '/api/query/health';
	$_SERVER['REQUEST_METHOD'] = 'GET';

	$request  = Request::fromGlobals();
	$response = ( new Router( new Database( $config ) ) )->dispatch( $request );

	$level = error_reporting( 0 );
	ob_start();
	$response->send();
	$body = ob_get_clean();
	error_reporting( $level );

	$decoded = json_decode( (string) $body, true );
	$data    = is_array( $decoded ) && is_array( $decoded['data'] ?? null ) ? $decoded['data'] : array();

	return array(
		'status' => $response->getStatus(),
		'data'   => $data,
	);
}

test( '健康检查内联：缓存未启用时整体 ok，redis 记 disabled，HTTP 200', function (): void {
	try {
		$result = healthResponse( null );

		assertSame( 200, $result['status'] );
		assertSame( 'ok', $result['data']['status'] ?? null );
		assertSame( 'ok', $result['data']['checks']['db'] ?? null );
		assertSame( 'disabled', $result['data']['checks']['redis'] ?? null );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '健康检查内联：缓存 ping 成功时 redis ok，HTTP 200', function (): void {
	try {
		$result = healthResponse( new HealthProbeBackend( true ) );

		assertSame( 200, $result['status'] );
		assertSame( 'ok', $result['data']['status'] ?? null );
		assertSame( 'ok', $result['data']['checks']['redis'] ?? null );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '健康检查内联：缓存 ping 返回 false 时降级，HTTP 恒 200、body 标 degraded', function (): void {
	try {
		$result = healthResponse( new HealthProbeBackend( false ) );

		assertSame( 200, $result['status'] );
		assertSame( 'degraded', $result['data']['status'] ?? null );
		assertSame( 'error', $result['data']['checks']['redis'] ?? null );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '健康检查内联：缓存探测抛异常时记为 error 不外抛，HTTP 恒 200、body 标 degraded', function (): void {
	try {
		$result = healthResponse( new HealthProbeBackend( null ) );

		assertSame( 200, $result['status'] );
		assertSame( 'degraded', $result['data']['status'] ?? null );
		assertSame( 'error', $result['data']['checks']['redis'] ?? null );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );
