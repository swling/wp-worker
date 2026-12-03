<?php
declare( strict_types=1 );

namespace App;

use InvalidArgumentException;
use RuntimeException;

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
		$this->redisEnabled  = (bool) ( $redis['enabled'] ?? false );
		$this->redisHost     = static::stringValue( $redis, 'host', '127.0.0.1' );
		$this->redisPort     = (int) static::stringValue( $redis, 'port', '6379' );
		$this->redisPassword = static::stringValue( $redis, 'password', '' );
		$this->redisDatabase = (int) static::stringValue( $redis, 'database', '0' );
		$this->redisPrefix   = static::stringValue( $redis, 'prefix', 'wpapi:' );
		$this->cacheTtl      = (int) static::stringValue( $redis, 'ttl', '300' );
	}

	/**
	 * 从配置数组构造配置对象。
	 *
	 * @param array<string, mixed> $config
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
	 * @throws RuntimeException 配置文件缺失时中断启动。
	 */
	public static function fromFile(): static {
		$path = dirname( __DIR__ ) . '/config.php';

		if ( ! is_file( $path ) ) {
			throw new RuntimeException(
				'缺少配置文件 config.php：请复制 config-simple.php 为 config.php，并填写数据库配置。'
			);
		}

		$config = require $path;

		return static::fromArray( is_array( $config ) ? $config : array() );
	}

	/**
	 * 读取字符串配置项：只接受标量，避免数组/对象破坏构造函数类型约束。
	 *
	 * @param array<string, mixed> $values
	 */
	private static function stringValue( array $values, string $key, string $default ): string {
		$value = $values[ $key ] ?? $default;

		return is_scalar( $value ) ? (string) $value : $default;
	}
}
