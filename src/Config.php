<?php
declare( strict_types=1 );

namespace App;

use InvalidArgumentException;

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

	private function __construct(
		string $dbType,
		string $dbHost,
		string $dbName,
		string $dbUser,
		string $dbPassword,
		int $dbPort,
		string $charset,
		string $tablePrefix,
		bool $debug,
	) {
		$this->dbType       = $dbType;
		$this->dbHost       = $dbHost;
		$this->dbName       = $dbName;
		$this->dbUser       = $dbUser;
		$this->dbPassword   = $dbPassword;
		$this->dbPort       = $dbPort;
		$this->charset      = $charset;
		$this->tablePrefix  = $tablePrefix;
		$this->debug        = $debug;
	}

	/**
	 * 从配置数组构造配置对象，校验数据库必填项。
	 *
	 * @param array<string, mixed> $config
	 * @throws InvalidArgumentException host / database / username 为空时中断启动。
	 */
	public static function fromArray( array $config ): static {
		$db  = isset( $config['db'] ) && is_array( $config['db'] ) ? $config['db'] : array();
		$app = isset( $config['app'] ) && is_array( $config['app'] ) ? $config['app'] : array();

		$host     = static::stringValue( $db, 'host', '' );
		$database = static::stringValue( $db, 'database', '' );
		$username = static::stringValue( $db, 'username', '' );

		if ( $host === '' || $database === '' || $username === '' ) {
			throw new InvalidArgumentException( '数据库配置不完整：host / database / username 均不能为空。' );
		}

		return new static(
			dbType:      static::stringValue( $db, 'type', 'mysql' ),
			dbHost:      $host,
			dbName:      $database,
			dbUser:      $username,
			dbPassword:  static::stringValue( $db, 'password', '' ),
			dbPort:      (int) static::stringValue( $db, 'port', '3306' ),
			charset:     static::stringValue( $db, 'charset', 'utf8mb4' ),
			tablePrefix: static::stringValue( $db, 'prefix', 'wp_' ),
			debug:       (bool) ( $app['debug'] ?? false ),
		);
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
