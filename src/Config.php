<?php
declare( strict_types=1 );

namespace App;

use InvalidArgumentException;
use RuntimeException;

/**
 * 只读配置对象。
 *
 * 把 config.php 的数组转换为强类型属性，并在启动阶段拦截数据库必填项为空的情况，
 * 后续代码只依赖属性，不再直接读取数组下标。缓存段只描述通用对象缓存参数，
 * 具体后端（当前为 Redis）的连接参数由后端类自己持有。
 */
final class Config {
	public readonly string $dbIdentity;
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
	public readonly string $homeUrl;
	public readonly int $tokenTtl;
	public readonly int $tokenRenewBefore;
	public readonly string $tokenSecret;

	public readonly bool $cacheEnabled;
	public readonly string $cachePrefix;
	public readonly int $cacheTtl;

	/**
	 * 接收配置文件的三段原始数组，在构造时解析为强类型属性并校验必填项。
	 *
	 * @param array<string, mixed> $db 数据库配置。
	 * @param array<string, mixed> $app 应用配置。
	 * @param array<string, mixed> $cache 通用缓存配置。
	 * @throws InvalidArgumentException host / database / username 为空时中断。
	 */
	private function __construct( array $db, array $app, array $cache ) {
		$host     = static::stringValue( $db, 'host', '' );
		$database = static::stringValue( $db, 'database', '' );
		$username = static::stringValue( $db, 'username', '' );

		if ( $host === '' || $database === '' || $username === '' ) {
			throw new InvalidArgumentException( 'Database configuration is incomplete: host, database and username are required.' );
		}

		$this->dbType        = static::stringValue( $db, 'type', 'mysql' );
		$this->dbHost        = $host;
		$this->dbName        = $database;
		$this->dbUser        = $username;
		$this->dbPassword    = static::stringValue( $db, 'password', '' );
		$this->dbPort        = (int) static::stringValue( $db, 'port', '3306' );
		$this->charset       = static::stringValue( $db, 'charset', 'utf8mb4' );
		$this->tablePrefix   = static::stringValue( $db, 'prefix', 'wp_' );
		$this->dbIdentity    = md5( $this->dbType . $this->dbHost . $this->dbPort . $this->dbName . $this->tablePrefix );
		$this->debug         = (bool) ( $app['debug'] ?? false );
		$this->apiOnly       = (bool) ( $app['api_only'] ?? false );
		$this->homeUrl       = rtrim( static::stringValue( $app, 'home_url', '' ), '/' );

		/**
		 * 缓存键前缀：命名空间加库标识派生的盐，多域名绑不同库时自动隔离；
		 * 具体后端的连接参数由后端类自己持有。
		 */
		$this->cacheEnabled = (bool) ( $cache['enabled'] ?? false );
		$this->cachePrefix  = rtrim( (string) $cache['prefix'], ':' ) . ':' . substr( $this->dbIdentity(), 0, 12 ) . ':';
		$this->cacheTtl     = (int) static::stringValue( $cache, 'ttl', '300' );

		/**
		 * 令牌有效期与续签阈值均可配置（秒），默认 30 天 / 7 天。
		 * 阈值不小于 TTL 时每次请求都续签，可用来测试续签链路；生产环境不要配得过大。
		 * token_secret 为独立签名密钥，留空时回退由数据库密码派生。
		 */
		$this->tokenTtl         = max( 60, (int) static::stringValue( $app, 'token_ttl', 3600 * 24 * 30 ) );
		$this->tokenRenewBefore = max( 60, (int) static::stringValue( $app, 'token_renew_before', 3600 * 24 * 7 ) );
		$this->tokenSecret      = static::stringValue( $app, 'token_secret', '' );
	}

	/**
	 * 数据库标识：md5( 连接参数 + 表前缀 )，代表同一份站点数据；构造时算好一次。
	 * @return string 数据库连接参数与表前缀的 md5 标识
	 */
	public function dbIdentity(): string {
		// 用于数据库连接复用、令牌签名密钥与缓存键隔离盐；哈希内容不能改动。
		return $this->dbIdentity;
	}

	/**
	 * 从配置数组构造配置对象。
	 *
	 * @param array<string, mixed> $config 原始配置数组，含 db / app / cache 三段
	 * @return static 由数组构造的配置实例
	 * @throws InvalidArgumentException 必填项为空时中断启动。
	 */
	public static function fromArray( array $config ): static {
		$db    = isset( $config['db'] ) && is_array( $config['db'] ) ? $config['db'] : array();
		$app   = isset( $config['app'] ) && is_array( $config['app'] ) ? $config['app'] : array();
		$cache = isset( $config['cache'] ) && is_array( $config['cache'] ) ? $config['cache'] : array();

		return new static( $db, $app, $cache );
	}

	/**
	 * 从项目根目录的 config.php 构造配置。
	 *
	 * @return static 由 config.php 构造的配置实例
	 * @throws RuntimeException 配置文件缺失时中断启动。
	 */
	public static function fromFile(): static {
		$path = WKR_ROOT . '/config.php';

		if ( ! is_file( $path ) ) {
			throw new RuntimeException(
				'Missing config.php: copy config-simple.php to config.php and fill in the database settings.'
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
