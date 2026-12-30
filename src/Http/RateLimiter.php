<?php
declare( strict_types=1 );

namespace App\Http;

use App\Cache\Backend\CacheBackendException;
use App\Cache\Backend\CacheBackendFactory;
use App\Cache\ObjectCache;
use App\Logging\Logger;
use function apply_filters;

/**
 * 请求限流：按「客户端 IP + 请求路径」在持久化后端计数，固定窗口。
 *
 * 阈值由每个接口类自己声明（$rateLimitMax / $rateLimitWindow），不进全局配置；
 * 外部可用 wkr_rate_limit_params 过滤器按接口类名调整。默认 0 表示不限流。
 * 持久层关闭（后端未启用或 cache.ttl 非正）、计数失败时一律放行，避免缓存故障升级为接口不可用；
 * 计数键沿用缓存前缀，因此多域名绑不同库时天然隔离。
 */
final class RateLimiter {
	/**
	 * 超限抛 429；max <= 0、后端不可用或计数失败时静默放行。
	 *
	 * $apiClass 是过滤器识别接口的依据；留空表示不做定制。
	 * @param Request $request 当前请求
	 * @param int $max 窗口内最大次数，小于等于 0 不限流
	 * @param int $window 窗口秒数
	 * @param string $apiClass 接口完整类名
	 * @return void 无返回值，超限抛 429
	 */
	public static function check( Request $request, int $max, int $window, string $apiClass = '' ): void {
		if ( $apiClass !== '' ) {
			$params = apply_filters(
				'wkr_rate_limit_params',
				array( 'max' => $max, 'window' => $window ),
				$apiClass
			);

			if ( is_array( $params ) ) {
				$max    = static::intParam( $params, 'max', $max );
				$window = static::intParam( $params, 'window', $window );
			}
		}

		if ( $max <= 0 ) {
			return;
		}
		$window = max( 1, $window );

		$backend = ObjectCache::getPersistentBackend();

		if ( $backend === null ) {
			return;
		}

		$key = static::key( $request );

		try {
			$count = $backend->change( $key, 1, false );

			if ( $count === false ) {
				return;
			}

			// 仅首次计数设置过期，避免每次请求都重置窗口导致永不超限。
			if ( $count === 1 ) {
				$backend->expire( $key, $window );
			}
		} catch ( CacheBackendException $e ) {
			Logger::error( 'Rate limiter counter failed: ' . $e->getMessage() );
			return;
		}

		if ( $count > $max ) {
			throw HttpException::tooManyRequests( $window );
		}
	}

	/**
	 * 过滤器只认可整数，非法类型按接口声明的原值处理，避免定制代码破坏限流。
	 * @param array $params 过滤器返回的数组
	 * @param string $key 参数键名
	 * @param int $default 缺省值
	 * @return int 取到的整数参数，非法值回退 $default
	 */
	private static function intParam( array $params, string $key, int $default ): int {
		$value = $params[ $key ] ?? null;

		if ( ! is_int( $value ) ) {
			return $default;
		}

		return $value;
	}

	/**
	 * 计数键：域名前缀 + IP + 路径。
	 *
	 * 不含查询串：否则改一个参数就换一个计数桶，防刷会被轻易绕过。
	 * @param Request $request 当前请求
	 * @return string 域名前缀 + IP + 路径构成的限流计数键
	 */
	private static function key( Request $request ): string {
		return CacheBackendFactory::prefix() . 'rate:' . md5( Request::getClientIp() . '|' . $request->getPath() );
	}
}
