<?php
declare( strict_types=1 );

namespace App\DB;

use App\Logging\Logger;
use Closure;
use Medoo\Medoo;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * 支持请求级统计与断线重连的 Medoo 连接。
 *
 * Medoo 只有在 logging 开启时才保留全部查询；worker 模式下连接跨请求复用，
 * 因此每个请求开始时清空日志，保证统计只覆盖当前请求。
 * 另外覆写 exec() 作为所有查询的唯一执行入口：只读查询遇到 MySQL 空闲断连时重建连接并重试一次，
 * 写操作不重试，避免服务端已执行但响应丢失时产生重复写入。
 */
final class LoggedMedoo extends Medoo {
	/** @var array<string, mixed> 原始构造参数，重连时复用 */
	private array $connectionOptions = array();

	/** @var int 事务嵌套深度；worker 常驻下每轮事务结束必须回到 0，避免连接串态 */
	private int $transactionDepth = 0;

	/**
	 * @param array<string, mixed> $options
	 */
	public function __construct( array $options ) {
		$this->connectionOptions = $options;
		parent::__construct( $options );
	}

	/**
	 * 所有查询的统一执行入口：仅只读查询在断连时重建连接并重试一次。
	 *
	 * 2013 Lost connection 可能发生在服务端已经执行之后，写操作重试存在重复执行风险，
	 * 因此写操作的断连错误也原样抛出，由调用方按幂等策略处理。
	 *
	 * @param string $statement SQL 语句
	 * @param array $map PDO 绑定参数
	 * @param ?callable $callback 可选执行回调
	 * @return ?PDOStatement 执行后的 PDOStatement，失败返回 null
	 */
	#[\Override]
	public function exec( string $statement, array $map = array(), ?callable $callback = null ): ?PDOStatement {
		$startedAt = hrtime( true );

		try {
			return parent::exec( $statement, $map, $callback );
		} catch ( PDOException $e ) {
			// 事务内禁止重连：重建 PDO 会丢掉事务边界，重试读也可能读到事务外状态。
			if ( $this->inTransaction() ) {
				throw $e;
			}

			// 断连只说明客户端没收到结果，不能证明 SQL 未执行；只有无副作用的查询才重试。
			if ( ! static::isConnectionLost( $e ) || ! static::isReadOnly( $statement ) ) {
				throw $e;
			}

			// 复用原始配置重建 PDO，保留当前实例的日志与统计状态。
			parent::__construct( $this->connectionOptions );

			return parent::exec( $statement, $map, $callback );
		} finally {
			// 重连与失败路径也计入耗时，阈值内的查询不会落盘。
			Logger::slowQuery( $statement, ( hrtime( true ) - $startedAt ) / 1e6 );
		}
	}

	/**
	 * 是否是无副作用的只读查询，只有这类语句可以安全重试。
	 *
	 * Medoo 读取一律生成 SELECT；INSERT / UPDATE / DELETE / DDL 等都不在这里放行，
	 * 即使 UPDATE 看起来幂等，重试也可能重复触发触发器或时间戳更新。
	 * @param string $statement SQL 语句
	 * @return bool 是否为只读 SELECT
	 */
	private static function isReadOnly( string $statement ): bool {
		return preg_match( '/\A\s*SELECT\b/i', $statement ) === 1;
	}

	/**
	 * 判断是否为 MySQL 连接断开：驱动错误码 2006 / 2013，或典型错误消息。
	 * @param PDOException $e 捕获到的 PDO 异常
	 * @return bool 是否为断连错误 2006 / 2013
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
	 * 在事务中执行一组写入：最外层开启并负责提交或回滚，内层直接加入外层事务。
	 * 任一异常都回滚最外层事务并原样重抛；worker 常驻下深度在 finally 归零。
	 *
	 * @param Closure $action 原子执行的写操作
	 * @return mixed 闭包返回值，供调用方取主键或受影响行数
	 * @throws RuntimeException 连接未初始化时中断
	 */
	public function transaction( Closure $action ): mixed {
		if ( $this->inTransaction() ) {
			return $action();
		}

		if ( ! $this->pdo instanceof PDO ) {
			throw new RuntimeException( 'Database connection is not initialized' );
		}

		$this->pdo->beginTransaction();
		++$this->transactionDepth;

		try {
			$result = $action();
			$this->pdo->commit();

			return $result;
		} catch ( Throwable $e ) {
			try {
				if ( $this->pdo->inTransaction() ) {
					$this->pdo->rollBack();
				}
			} catch ( Throwable ) {
				// 回滚失败不掩盖原始异常，连接异常留给后续查询按断连策略处理。
			}
			throw $e;
		} finally {
			$this->transactionDepth = 0;
		}
	}

	/**
	 * 当前连接是否处于本类开启的事务中，用于禁止事务内重连。
	 * @return bool true 表示正在事务内
	 */
	public function inTransaction(): bool {
		return $this->transactionDepth > 0;
	}

	/**
	 * 清空已记录的查询，避免 worker 模式下累积上一轮请求的数据。
	 * @return void 无返回值
	 */
	public function resetLog(): void {
		$this->logs = array();
	}

	/**
	 * 当前请求执行的查询条数。
	 *
	 * 仅 debug 模式（logging 开启）下为完整条数；非 debug 模式 Medoo 只保留最后一条，
	 * 此时该值不作为统计依据，buildMeta() 也不会读取它。
	 * @return int 当前请求已执行的查询条数
	 */
	public function queryCount(): int {
		return count( $this->logs );
	}

	/**
	 * 当前请求每条 SQL 的参数插值文本与执行耗时（毫秒），仅在 debug 模式调用。
	 *
	 * Medoo 的日志项第三位是 execute() 的秒数，直接换算成毫秒，避免重复计时。
	 * @return array<int, array{sql: string, duration: float}>
	 */
	public function loggedQueries(): array {
		$queries = array();

		foreach ( $this->logs as $log ) {
			$queries[] = array(
				'sql'      => $this->generate( $log[0], $log[1] ),
				'duration' => round( $log[2] * 1000, 3 ),
			);
		}

		return $queries;
	}
}
