<?php
declare( strict_types=1 );

namespace App;

use PDO;

/**
 * Medoo 连接持有者。
 *
 * 首次访问 connection() 时按 Config 建立连接，后续请求复用同一个实例，
 * 避免 worker 模式下每个请求重复建连。仅 debug 模式记录完整查询日志，按请求清空以避免累积。
 */
final class Database {
	private ?LoggedMedoo $connection = null;

	private readonly Config $config;

	public function __construct( Config $config ) {
		$this->config = $config;
	}

	/**
	 * Worker 启动后只建立一次连接，后续请求复用同一个 Medoo 实例。
	 */
	public function connection(): LoggedMedoo {
		if ( $this->connection === null ) {
			$this->connection = new LoggedMedoo(
				array(
					'type'     => $this->config->dbType,
					'host'     => $this->config->dbHost,
					'database' => $this->config->dbName,
					'username' => $this->config->dbUser,
					'password' => $this->config->dbPassword,
					'port'     => $this->config->dbPort,
					'charset'  => $this->config->charset,
					'prefix'   => $this->config->tablePrefix,
					'logging'  => $this->config->debug,
					'error'    => PDO::ERRMODE_EXCEPTION,
				)
			);
		}

		return $this->connection;
	}

	/**
	 * 每个请求开始时清空查询日志；连接尚未建立时无需处理。
	 */
	public function resetLog(): void {
		$this->connection?->resetLog();
	}

	/**
	 * 当前请求执行的查询条数。
	 */
	public function queryCount(): int {
		return $this->connection?->queryCount() ?? 0;
	}

	/**
	 * 当前请求的 SQL 列表，仅在 debug 模式下调用。
	 *
	 * @return array<int, string>
	 */
	public function loggedSql(): array {
		return $this->connection?->loggedSql() ?? array();
	}
}
