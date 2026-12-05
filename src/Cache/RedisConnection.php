<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Config;
use Redis;

/**
 * worker 内共享的 Redis 连接持有者。
 *
 * QueryCache 与 ObjectCache 都从这里取连接，避免同一进程对同一 Redis 出现两条长连接。
 * 连接按 redisIdentity（连接参数）各持一条并常驻：多域名绑定不同 Redis 时
 * 交替请求只切换指针，不重复建连；读写失败时 drop() 丢弃当前标识的连接，
 * 下次 get() 重建。Invalidator 面向独立 PHP 进程，仍用 RedisFactory 建短连接，
 * 不经过本类。
 */
final class RedisConnection {
	private static ?Config $config = null;

	/**
	 * 当前请求的 Redis 连接标识，由 configure() 每请求设置。
	 */
	private static string $identity = '';

	/**
	 * 连接缓存：redisIdentity => Redis。只缓存建连成功的结果，
	 * 失败（null）不入表，下次 get() 自动重试。
	 *
	 * @var array<string, Redis>
	 */
	private static array $connections = array();

	/**
	 * 每请求注入当前配置：记录连接标识供 get()/drop() 定位连接，
	 * 缓存键在调用处用当前请求的 redisPrefix 现拼（含数据库标识派生的盐），
	 * 不同域名的键天然隔离。
	 *
	 * @param Config $config 当前请求的配置。
	 * @return void 无返回值，切换配置时丢弃旧连接
	 */
	public static function configure( Config $config ): void {
		static::$config   = $config;
		static::$identity = $config->redisIdentity();
	}

	/**
	 * 取得配置：未注入时退回读取 config.php，供 bootstrap 后直接调用函数的场景使用。
	 *
	 * @return Config
	 */
	public static function config(): Config {
		if ( static::$config === null ) {
			static::$config = Config::fromFile();
			static::configure( static::$config );
		}

		return static::$config;
	}

	/**
	 * 取得当前标识的共享连接：首次调用时建立，之后复用；不可用时返回 null。
	 *
	 * @return ?Redis 可用连接，或 null。
	 */
	public static function get(): ?Redis {
		if ( ! array_key_exists( static::$identity, static::$connections ) ) {
			$redis = RedisFactory::create( static::config() );

			// 建连失败不入缓存表，保留下次重试的机会（与旧版 null 重试语义一致）。
			if ( $redis === null ) {
				return null;
			}

			static::$connections[ static::$identity ] = $redis;
		}

		return static::$connections[ static::$identity ];
	}

	/**
	 * 丢弃当前标识的连接：读写失败时调用，下次 get() 会重建；
	 * 其它 Redis 标识的连接不受影响。
	 * @return void 无返回值，丢弃当前连接
	 */
	public static function drop(): void {
		unset( static::$connections[ static::$identity ] );
	}
}
