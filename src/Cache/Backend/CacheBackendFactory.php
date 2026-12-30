<?php
declare( strict_types=1 );

namespace App\Cache\Backend;

use App\Cache\Backend\CacheBackend;
use App\Cache\Backend\RedisBackend;
use App\Cache\Backend\RedisConnection;
use App\Config;
use Redis;

/**
 * 持久化缓存后端的统一入口：配置注入、实现选择与键命名都从这里读取。
 *
 * 默认按当前请求配置使用 RedisBackend；setBackend() 可在启动或测试中换成其它实现，
 * 之后对象缓存、查询缓存、限流与健康探测全部走新后端，调用方不感知具体存储。
 */
final class CacheBackendFactory {
	/**
	 * 外部注入的后端；null 表示按配置选择默认实现。
	 */
	private static ?CacheBackend $backend = null;

	/**
	 * 默认后端的共享实例；RedisBackend 无请求级状态，进程内复用。
	 */
	private static ?CacheBackend $defaultBackend = null;

	/**
	 * 每请求注入当前配置：后端实现据此选择连接，命名空间从通用缓存配置读取。
	 *
	 * @param Config $config 当前请求的配置。
	 * @return void 无返回值。
	 */
	public static function configure( Config $config ): void {
		RedisConnection::configure( $config );
	}

	/**
	 * 替换持久化后端；传 null 恢复按配置选择。
	 *
	 * @param ?CacheBackend $backend 后端实现，null 为默认实现。
	 * @return void 无返回值。
	 */
	public static function setBackend( ?CacheBackend $backend ): void {
		static::$backend = $backend;
	}

	/**
	 * 取得当前请求的持久化后端；未启用或扩展缺失时返回 null。
	 *
	 * @return ?CacheBackend 可用后端，或 null。
	 */
	public static function current(): ?CacheBackend {
		if ( static::$backend !== null ) {
			return static::$backend;
		}

		$config = RedisConnection::config();

		if ( ! $config->cacheEnabled || ! class_exists( Redis::class ) ) {
			return null;
		}

		return static::$defaultBackend ??= new RedisBackend();
	}

	/**
	 * 读取当前请求的缓存键前缀。
	 *
	 * @return string 缓存键前缀。
	 */
	public static function prefix(): string {
		return RedisConnection::config()->cachePrefix;
	}

	/**
	 * 读取全局默认缓存 TTL，供对象缓存、多行结果缓存与查询缓存共用。
	 *
	 * @return int 默认缓存秒数。
	 */
	public static function defaultTtl(): int {
		return RedisConnection::config()->cacheTtl;
	}
}
