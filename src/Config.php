<?php
declare( strict_types=1 );

namespace App;

use InvalidArgumentException;
use Exception;

/**
 * 只读配置对象。
 *
 * 把 config.php 的数组转换为强类型属性，并在启动阶段拦截数据库必填项为空的情况，
 * 后续代码只依赖属性，不再直接读取数组下标。
 */
final class Config {
	public readonly string $dbType;
	public readonly string $dbHost;
	public readonly string $dbName;
	public readonly string $dbUser;
	public readonly string $dbPassword;
	public readonly int $dbPort;
	public readonly string $charset;
	public readonly string $tablePrefix;
	public readonly bool $debug;
	public readonly bool $apiOnly;
	public readonly int $tokenTtl;
	public readonly int $tokenRenewBefore;

	public readonly bool $redisEnabled;
	public readonly string $redisHost;
	public readonly int $redisPort;
	public readonly string $redisPassword;
	public readonly int $redisDatabase;
	public readonly string $redisPrefix;
	public readonly int $cacheTtl;

	/**
	 * 接收配置文件的三段原始数组，在构造时解析为强类型属性并校验必填项。
	 *
	 * @param array<string, mixed> $db
	 * @param array<string, mixed> $app
	 * @param array<string, mixed> $redis
	 * @throws InvalidArgumentException host / database / username 为空时中断。
	 */
	private function __construct( array $db, array $app, array $redis ) {
		$host     = static::stringValue( $db, 'host', '' );
		$database = static::stringValue( $db, 'database', '' );
		$username = static::stringValue( $db, 'username', '' );

		if ( $host === '' || $database === '' || $username === '' ) {
			throw new InvalidArgumentException( '数据库配置不完整：host / database / username 均不能为空。' );
		}

		$this->dbType        = static::stringValue( $db, 'type', 'mysql' );
		$this->dbHost        = $host;
		$this->dbName        = $database;
		$this->dbUser        = $username;
		$this->dbPassword    = static::stringValue( $db, 'password', '' );
		$this->dbPort        = (int) static::stringValue( $db, 'port', '3306' );
		$this->charset       = static::stringValue( $db, 'charset', 'utf8mb4' );
		$this->tablePrefix   = static::stringValue( $db, 'prefix', 'wp_' );
		$this->debug         = (bool) ( $app['debug'] ?? false );
		$this->apiOnly       = (bool) ( $app['api_only'] ?? false );
		$this->redisEnabled  = (bool) ( $redis['enabled'] ?? false );
		$this->redisHost     = static::stringValue( $redis, 'host', '127.0.0.1' );
		$this->redisPort     = (int) static::stringValue( $redis, 'port', '6379' );
		$this->redisPassword = static::stringValue( $redis, 'password', '' );
		$this->redisDatabase = (int) static::stringValue( $redis, 'database', '0' );
		// 缓存键前缀：配置的 namespace + 数据库标识派生的盐，多域名绑不同数据库时
		// 缓存自动隔离，用户无需按域名手工设置 prefix（思路同 WP_CACHE_KEY_SALT）。
		$this->redisPrefix   = rtrim( static::stringValue( $redis, 'prefix', 'wpapi:' ), ':' )
			. ':' . substr( $this->dbIdentity(), 0, 12 ) . ':';
		$this->cacheTtl      = (int) static::stringValue( $redis, 'ttl', '300' );

		// 令牌有效期与续签阈值均可配置（秒），默认 30 天 / 7 天。阈值不小于 TTL 时
		// 每次请求都续签，可用来测试续签链路；生产环境不要配得过大。
		$this->tokenTtl         = max( 60, (int) static::stringValue( $app, 'token_ttl', 3600 * 24 * 30 ) );
		$this->tokenRenewBefore = max( 60, (int) static::stringValue( $app, 'token_renew_before', 3600 * 24 * 7 ) );
	}

	/**
	 * 数据库连接标识：md5( 连接参数 + 表前缀 )。
	 *
	 * 多域名各自绑定不同数据库时（映射写在 config.php 里，见该文件注释），
	 * Application 按此标识决定是否复用已建立的连接，思路同 WP_CACHE_KEY_SALT
	 * = md5($db . $table_prefix)：标识相同即同一份数据，复用即可。
	 * @return string 数据库连接参数与表前缀的 md5 标识
	 */
	public function dbIdentity(): string {
		return md5( $this->dbType . $this->dbHost . $this->dbPort . $this->dbName . $this->tablePrefix );
	}

	/**
	 * Redis 连接标识：只含连接本身参数，不含 prefix。
	 *
	 * 多域名共用同一 Redis 实例时标识相同，长连接跨域名复用；
	 * 缓存键在每次调用时用当前请求的 redisPrefix 现拼，不同域名的键天然隔离。
	 * @return string Redis 连接参数的 md5 标识，不含前缀
	 */
	public function redisIdentity(): string {
		return md5(
			$this->redisHost . $this->redisPort . $this->redisDatabase . $this->redisPassword
			. ( $this->redisEnabled ? '1' : '0' )
		);
	}

	/**
	 * 从配置数组构造配置对象。
	 *
	 * @param array<string, mixed> $config
	 * @return static 由数组构造的配置实例
	 * @throws InvalidArgumentException 必填项为空时中断启动。
	 */
	public static function fromArray( array $config ): static {
		$db    = isset( $config['db'] ) && is_array( $config['db'] ) ? $config['db'] : array();
		$app   = isset( $config['app'] ) && is_array( $config['app'] ) ? $config['app'] : array();
		$redis = isset( $config['redis'] ) && is_array( $config['redis'] ) ? $config['redis'] : array();

		return new static( $db, $app, $redis );
	}

	/**
	 * 从项目根目录的 config.php 构造配置。
	 *
	 * @return static 由 config.php 构造的配置实例
	 * @throws Exception 配置文件缺失时中断启动。
	 */
	public static function fromFile(): static {
		$path = dirname( __DIR__ ) . '/config.php';

		if ( ! is_file( $path ) ) {
			throw new Exception(
				'缺少配置文件 config.php：请复制 config-simple.php 为 config.php，并填写数据库配置。'
			);
		}

		$config = require $path;

		return static::fromArray( is_array( $config ) ? $config : array() );
	}

	/**
	 * 读取字符串配置项：只接受标量，避免数组/对象破坏构造函数类型约束。
	 * 默认值允许直接写 int（如 3600 * 24 * 30），调用处可读性更好。
	 *
	 * @param string $key 键名
	 * @param string|int $default 缺省值
	 * @param array<string, mixed> $values
	 * @return string 取到的字符串值，缺省为 $default
	 */
	private static function stringValue( array $values, string $key, string|int $default ): string {
		$value = $values[ $key ] ?? $default;

		return is_scalar( $value ) ? (string) $value : (string) $default;
	}
}
