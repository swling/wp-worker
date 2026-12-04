<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Config;
use Redis;

/**
 * worker 内共享的 Redis 连接持有者。
 *
 * QueryCache 与 ObjectCache 都从这里取连接，避免同一进程出现两条长连接。
 * 连接懒加载后常驻；任一使用方读写失败时调用 drop() 丢弃，下次调用重建，
 * 两套缓存随之一起切换。Invalidator 面向独立 PHP 进程，仍用 RedisFactory
 * 建短连接，不经过本类。
 */
final class RedisConnection {
	private static ?Config $config = null;
	private static ?Redis  $redis  = null;

	/**
	 * 启动期注入配置，避免全局函数路径再读一次 config.php。
	 * 配置对象变化时丢弃旧连接，防止测试等场景复用到旧配置建的连接。
	 *
	 * @param Config $config 应用配置。
	 */
	public static function configure( Config $config ): void {
		if ( static::$config !== null && static::$config !== $config ) {
			static::$redis = null;
		}

		static::$config = $config;
	}

	/**
	 * 取得配置：未注入时退回读取 config.php，供 bootstrap 后直接调用函数的场景使用。
	 *
	 * @return Config
	 */
	public static function config(): Config {
		if ( static::$config === null ) {
			static::$config = Config::fromFile();
		}

		return static::$config;
	}

	/**
	 * 取得共享连接：首次调用时建立，之后复用；不可用时返回 null。
	 *
	 * @return ?Redis 可用连接，或 null。
	 */
	public static function get(): ?Redis {
		if ( static::$redis === null ) {
			static::$redis = RedisFactory::create( static::config() );
		}

		return static::$redis;
	}

	/**
	 * 丢弃连接：读写失败时调用，下次 get() 会重建。
	 */
	public static function drop(): void {
		static::$redis = null;
	}
}
