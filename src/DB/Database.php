<?php
declare( strict_types=1 );

namespace App\DB;

use App\Config;
use App\DB\Table\Wpdb;
use PDO;

/**
 * Medoo 连接持有者。
 *
 * 首次访问 connection() 时按 Config 建立连接，后续请求复用同一个实例，
 * 避免 worker 模式下每个请求重复建连。仅 debug 模式记录完整查询日志，按请求清空以避免累积。
 */
final class Database {
	private ?LoggedMedoo $connection = null;

	private ?Wpdb $wpdb = null;

	private readonly Config $config;

	/**
	 * @param Config $config 数据库与连接参数配置
	 */
	public function __construct( Config $config ) {
		$this->config = $config;
	}

	/**
	 * Worker 启动后只建立一次连接，后续请求复用同一个 Medoo 实例。
	 * @return LoggedMedoo 当前配置对应的 Medoo 连接，懒加载并复用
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
	 * 返回旧代码可复用的 $wpdb 兼容实例，底层仍共用同一个 LoggedMedoo 连接。
	 * @return Wpdb 复用同一连接的 $wpdb 兼容实例
	 */
	public function wpdb(): Wpdb {
		if ( $this->wpdb === null ) {
			$this->wpdb = new Wpdb( $this->connection(), $this->config->tablePrefix, $this->config->charset );
		}

		return $this->wpdb;
	}

	/**
	 * 每个请求开始时清空查询日志与 wpdb 的查询状态；连接尚未建立时无需处理。
	 * @return void 无返回值
	 */
	public function resetLog(): void {
		$this->connection?->resetLog();
		$this->wpdb?->reset();
	}

	/**
	 * 当前请求执行的查询条数。
	 * @return int 当前请求已执行的查询条数
	 */
	public function queryCount(): int {
		return $this->connection?->queryCount() ?? 0;
	}

	/**
	 * 当前请求每条 SQL 的文本与执行耗时（毫秒），仅在 debug 模式下调用。
	 * @return array<int, array{sql: string, duration: float}>
	 */
	public function loggedQueries(): array {
		return $this->connection?->loggedQueries() ?? array();
	}
}
