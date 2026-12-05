<?php
declare( strict_types=1 );

namespace App\Health;

use App\Cache\RedisConnection;
use App\DB\Database;
use RedisException;
use Throwable;

/**
 * 健康探测：检查数据库与 Redis 是否可用。
 *
 * 不抛异常：任何一项失败都作为状态数据返回，让健康检查接口本身始终能给出
 * 结构化响应。Redis 未启用时记为 disabled，不算故障。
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
	 * Redis 未启用时按 disabled 处理；连接失败时丢弃连接以便下次重建。
	 * @return string Redis 状态：ok / disabled / fail
	 */
	private static function redis(): string {
		if ( ! RedisConnection::config()->redisEnabled ) {
			return 'disabled';
		}

		$redis = RedisConnection::get();
		if ( $redis === null ) {
			return 'error';
		}

		try {
			$redis->ping();
			return 'ok';
		} catch ( RedisException $e ) {
			RedisConnection::drop();
			return 'error';
		}
	}
}
