<?php
declare( strict_types=1 );

namespace App\Health;

use App\Cache\CacheBackendException;
use App\Cache\CacheBackendFactory;
use App\DB\Database;
use Throwable;

/**
 * 健康探测：检查数据库与持久化缓存后端是否可用。
 *
 * 不抛异常：任何一项失败都作为状态数据返回，让健康检查接口本身始终能给出
 * 结构化响应。后端未启用时记为 disabled，不算故障。对外状态字段沿用 redis。
 */
final class Probe {
	/**
	 * @param Database $database 数据库连接
	 * @return array{status: string, db: string, redis: string}
	 */
	public static function check( Database $database ): array {
		$db    = static::database( $database );
		$redis = static::redis();

		return array(
			'status' => $db === 'ok' && $redis !== 'error' ? 'ok' : 'degraded',
			'db'     => $db,
			'redis'  => $redis,
		);
	}

	/**
	 * 用最轻量的 SELECT 1 验证连接可用。
	 * @param Database $database 数据库连接
	 * @return string 数据库状态：ok 或 fail
	 */
	private static function database( Database $database ): string {
		try {
			$database->connection()->query( 'SELECT 1' );
			return 'ok';
		} catch ( Throwable $e ) {
			return 'error';
		}
	}

	/**
	 * 后端未启用时按 disabled 处理；探测失败记为 error。
	 * @return string 缓存后端状态：ok / disabled / error
	 */
	private static function redis(): string {
		$backend = CacheBackendFactory::current();

		if ( $backend === null ) {
			return 'disabled';
		}

		try {
			return $backend->ping() ? 'ok' : 'error';
		} catch ( CacheBackendException ) {
			return 'error';
		}
	}
}
