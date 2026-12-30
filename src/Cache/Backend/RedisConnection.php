<?php
declare( strict_types=1 );

namespace App\Cache\Backend;

use App\Cache\Backend\RedisFactory;
use App\Config;
use Redis;
use function apply_filters;

/**
 * worker 内共享的 Redis 连接持有者。
 *
 * 默认连接参数由本类持有，不在 config.php 配置；少数环境可用
 * wkr_redis_connection_params 覆盖，覆盖值参与连接标识计算。
 * RedisBackend 从这里取连接，QueryCache 与 ObjectCache 共用同一条连接，避免重复建连。
 * 连接按最终参数各持一条并常驻：多域名绑定不同 Redis 时交替请求只切换指针，
 * 不重复建连；读写失败时 drop() 丢弃当前标识的连接，下次 get() 重建。
 * Invalidator 在独立 PHP 进程中也经 RedisBackend 复用这套连接规则。
 */
final class RedisConnection {
	/**
	 * 默认连接参数；config.php 只保留通用缓存开关、前缀与 TTL。
	 *
	 * @var array{host: string, port: int, password: string, database: int}
	 */
	private const DEFAULT_PARAMS = array(
		'host'     => '127.0.0.1',
		'port'     => 6379,
		'password' => '',
		'database' => 0,
	);

	private static ?Config $config = null;

	/**
	 * 当前请求最终使用的连接参数，由 configure() 解析钩子后设置。
	 *
	 * @var array{host: string, port: int, password: string, database: int}
	 */
	private static array $params = array();

	/**
	 * 当前请求的 Redis 连接标识，由 configure() 每请求设置。
	 */
	private static string $identity = '';

	/**
	 * 连接缓存：连接标识 => Redis。只缓存建连成功的结果，
	 * 失败（null）不入表，下次 get() 自动重试。
	 *
	 * @var array<string, Redis>
	 */
	private static array $connections = array();

	/**
	 * 每请求注入当前配置：解析连接参数钩子后用最终参数算出标识，
	 * 供 get()/drop() 定位连接。缓存键前缀由 Config 从通用缓存配置派生，
	 * 不同域名的键天然隔离。
	 *
	 * @param Config $config 当前请求的配置。
	 * @return void 无返回值。
	 */
	public static function configure( Config $config ): void {
		static::$config   = $config;
		static::$params   = static::resolveParams( $config );
		// 连接标识只含连接参数，用于复用长连接；缓存隔离由 Config 的 cachePrefix 负责。
		static::$identity = md5( static::$params['host'] . '|' . static::$params['port'] . '|' . static::$params['password'] . '|' . static::$params['database'] );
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
	 * 取得当前请求的连接标识；未注入配置时按 config.php 解析。
	 *
	 * @return string 最终连接参数的 md5 标识。
	 */
	public static function identity(): string {
		static::config();

		return static::$identity;
	}

	/**
	 * 取得当前标识的共享连接：首次调用时建立，之后复用；不可用时返回 null。
	 *
	 * @return ?Redis 可用连接，或 null。
	 */
	public static function get(): ?Redis {
		if ( ! static::config()->cacheEnabled ) {
			return null;
		}

		if ( ! array_key_exists( static::$identity, static::$connections ) ) {
			$redis = RedisFactory::create( static::$params );

			// 建连失败不记入连接表，保留下次重试的机会。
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

	/**
	 * 解析连接参数：默认值经钩子覆盖后规整类型，非数组返回值按默认值处理。
	 *
	 * @param Config $config 当前请求的配置，作为过滤器的第二个参数。
	 * @return array{host: string, port: int, password: string, database: int} 最终连接参数。
	 */
	private static function resolveParams( Config $config ): array {
		$params = apply_filters( 'wkr_redis_connection_params', static::DEFAULT_PARAMS, $config );

		if ( ! is_array( $params ) ) {
			return static::DEFAULT_PARAMS;
		}

		return array(
			'host'     => static::stringParam( $params, 'host' ),
			'port'     => static::intParam( $params, 'port' ),
			'password' => static::stringParam( $params, 'password' ),
			'database' => static::intParam( $params, 'database' ),
		);
	}

	/**
	 * 读取字符串参数，非法值回退默认值。
	 *
	 * @param array<string, mixed> $params 钩子返回的参数。
	 * @param string $key 参数名。
	 * @return string 规整后的参数值。
	 */
	private static function stringParam( array $params, string $key ): string {
		$value = $params[ $key ] ?? static::DEFAULT_PARAMS[ $key ];

		return is_scalar( $value ) ? (string) $value : (string) static::DEFAULT_PARAMS[ $key ];
	}

	/**
	 * 读取整数参数，非法值回退默认值。
	 *
	 * @param array<string, mixed> $params 钩子返回的参数。
	 * @param string $key 参数名。
	 * @return int 规整后的参数值。
	 */
	private static function intParam( array $params, string $key ): int {
		$value = $params[ $key ] ?? static::DEFAULT_PARAMS[ $key ];

		return is_numeric( $value ) ? (int) $value : (int) static::DEFAULT_PARAMS[ $key ];
	}
}
