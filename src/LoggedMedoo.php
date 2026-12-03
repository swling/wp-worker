<?php
declare( strict_types=1 );

namespace App;

use Medoo\Medoo;
use PDO;
use PDOException;
use PDOStatement;

/**
 * 支持请求级统计与断线重连的 Medoo 连接。
 *
 * Medoo 只有在 logging 开启时才保留全部查询；worker 模式下连接跨请求复用，
 * 因此每个请求开始时清空日志，保证统计只覆盖当前请求。
 * 另外覆写 exec() 作为所有查询的唯一执行入口：遇到 MySQL 空闲断连时重建连接并重试一次。
 */
final class LoggedMedoo extends Medoo {
	/** @var array<string, mixed> 原始构造参数，重连时复用 */
	private array $connectionOptions = array();

	/**
	 * @param array<string, mixed> $options
	 */
	public function __construct( array $options ) {
		$this->connectionOptions = $options;
		parent::__construct( $options );
	}

	/**
	 * 所有查询的统一执行入口：断连时重建连接并重试一次。
	 *
	 * 非断连错误原样抛出，避免掩盖真正的 SQL 错误；重试仍失败时也直接抛出。
	 */
	#[\Override]
	public function exec( string $statement, array $map = array(), ?callable $callback = null ): ?PDOStatement {
		try {
			return parent::exec( $statement, $map, $callback );
		} catch ( PDOException $e ) {
			if ( ! static::isConnectionLost( $e ) ) {
				throw $e;
			}

			// 复用原始配置重建 PDO，保留当前实例的日志与统计状态。
			parent::__construct( $this->connectionOptions );

			return parent::exec( $statement, $map, $callback );
		}
	}

	/**
	 * 判断是否为 MySQL 连接断开：驱动错误码 2006 / 2013，或典型错误消息。
	 */
	private static function isConnectionLost( PDOException $e ): bool {
		$info = $e->errorInfo;

		if ( is_array( $info ) && isset( $info[1] ) ) {
			$code = (int) $info[1];

			if ( $code === 2006 || $code === 2013 ) {
				return true;
			}
		}

		$message = strtolower( $e->getMessage() );

		return str_contains( $message, 'server has gone away' )
			|| str_contains( $message, 'lost connection' );
	}

	/**
	 * 清空已记录的查询，避免 worker 模式下累积上一轮请求的数据。
	 */
	public function resetLog(): void {
		$this->logs = array();
	}

	/**
	 * 当前请求执行的查询条数。
	 *
	 * 仅 debug 模式（logging 开启）下为完整条数；非 debug 模式 Medoo 只保留最后一条，
	 * 此时该值不作为统计依据，buildMeta() 也不会读取它。
	 */
	public function queryCount(): int {
		return count( $this->logs );
	}

	/**
	 * 当前请求的 SQL 列表（参数已插值），仅在 debug 模式调用。
	 *
	 * @return array<int, string>
	 */
	public function loggedSql(): array {
		return array_column( $this->log(), 0 );
	}
}
