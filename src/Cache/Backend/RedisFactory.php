<?php
declare( strict_types=1 );

namespace App\Cache\Backend;

use App\Logging\Logger;
use Redis;
use RedisException;

/**
 * Redis 连接工厂。
 *
 * 默认参数由 RedisConnection 持有，本类只按传入的最终参数建连；
 * Redis 不可用时返回 null，各调用方按自身语义降级，不中断业务。
 */
final class RedisFactory {
	private const CONNECT_TIMEOUT = 0.2;
	private const READ_TIMEOUT    = 0.2;

	/**
	 * 建立 Redis 连接；扩展缺失或连接失败时返回 null，调用方直接查库。
	 *
	 * 连接与读取超时均为 0.2 秒，失败只记日志不抛异常，避免缓存故障影响查询接口。
	 * 有密码才 auth，库编号大于 0 才 select。
	 *
	 * @param array{host: string, port: int, password: string, database: int} $params 已解析的连接参数。
	 * @return ?Redis 可用连接，或 null。
	 */
	public static function create( array $params ): ?Redis {
		if ( ! class_exists( Redis::class ) ) {
			return null;
		}

		$redis = new Redis();

		try {
			if ( ! $redis->connect( $params['host'], $params['port'], static::CONNECT_TIMEOUT ) ) {
				return null;
			}

			$redis->setOption( Redis::OPT_READ_TIMEOUT, static::READ_TIMEOUT );

			if ( $params['password'] !== '' ) {
				$redis->auth( $params['password'] );
			}

			if ( $params['database'] > 0 ) {
				$redis->select( $params['database'] );
			}

			return $redis;
		} catch ( RedisException $e ) {
			Logger::error( 'Redis connection failed: ' . $e->getMessage() );
			return null;
		}
	}
}
