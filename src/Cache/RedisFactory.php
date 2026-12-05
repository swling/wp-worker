<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Config;
use App\Logging\Logger;
use Redis;
use RedisException;

/**
 * Redis 连接工厂。
 *
 * worker 侧由 RedisConnection 统一持有长连接，QueryCache 与 ObjectCache 共用；
 * Invalidator 每次调用建立短连接。
 * Redis 不可用时返回 null，调用方退回无缓存路径，不中断业务。
 */
final class RedisFactory {
	private const CONNECT_TIMEOUT = 0.2;
	private const READ_TIMEOUT    = 0.2;

	/**
	 * 建立 Redis 连接；未启用、扩展缺失或连接失败时返回 null，调用方走 bypass。
	 *
	 * 连接与读取超时均为 0.2 秒，失败只记日志不抛异常，避免缓存故障影响查询接口。
	 * 有密码才 auth，库编号大于 0 才 select。
	 *
	 * @param Config $config 已加载的配置对象。
	 * @return ?Redis 可用连接，或 null。
	 */
	public static function create( Config $config ): ?Redis {
		if ( ! $config->redisEnabled || ! class_exists( Redis::class ) ) {
			return null;
		}

		$redis = new Redis();

		try {
			if ( ! $redis->connect( $config->redisHost, $config->redisPort, static::CONNECT_TIMEOUT ) ) {
				return null;
			}

			$redis->setOption( Redis::OPT_READ_TIMEOUT, static::READ_TIMEOUT );

			if ( $config->redisPassword !== '' ) {
				$redis->auth( $config->redisPassword );
			}

			if ( $config->redisDatabase > 0 ) {
				$redis->select( $config->redisDatabase );
			}

			return $redis;
		} catch ( RedisException $e ) {
			Logger::error( 'Redis 连接失败：' . $e->getMessage() );
			return null;
		}
	}
}
