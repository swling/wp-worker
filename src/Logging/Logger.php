<?php
declare( strict_types=1 );

namespace App\Logging;

use App\Http\Request;
use Throwable;

/**
 * 统一日志出口：业务错误、PHP 错误 / 异常 / 致命错误、慢查询都走这里。
 *
 * 日志写项目 logs/ 子目录，不写系统日志：按类别命名，即 error.log / warning.log /
 * php.log / exception.log / fatal.log / slow.log。相对路径按项目根目录解析，绝对路径按原样使用；
 * 目录会自动创建。多域名共用一份部署日志，不按域名分文件。每条日志带上客户端 IP
 * 与请求地址，便于从日志反查是哪次请求触发的。
 *
 * 参考 wnd-frontend 的 Wnd_Error_Handler：错误按类别落盘、记录请求上下文；
 * 但不照搬它向响应输出错误正文的行为，避免污染本服务的 JSON 响应。
 */
final class Logger {
	// 目录与阈值是实现约定，不进配置：日志固定在项目 logs/ 子目录，不写系统日志。
	private const DIR = 'logs';

	// 慢查询阈值（毫秒），超过才落盘。
	private const SLOW_QUERY_MS = 200;

	private static string $context = '';

	/**
	 * @param Request $request 当前请求
	 * @return void 无返回值，上下文供后续日志复用
	 */
	public static function setRequest( Request $request ): void {
		$host = $_SERVER['HTTP_HOST'] ?? '';
		$uri  = $_SERVER['REQUEST_URI'] ?? $request->path();

		static::$context = 'Request from ' . Request::clientIp() . '. @'
			. ( is_scalar( $host ) ? (string) $host : '' )
			. ( is_scalar( $uri ) ? (string) $uri : '' );
	}

	/**
	 * worker 常驻模式下清空日志上下文：$context 是跨请求的静态态，
	 * 在每请求 setRequest() 之前若触发错误，会带上上一请求的客户端信息，故由 RequestState 每请求开头清。
	 * @return void 无返回值
	 */
	public static function resetContext(): void {
		static::$context = '';
	}

	/**
	 * @param string $message 错误描述
	 * @return void 无返回值
	 */
	public static function error( string $message ): void {
		static::write( 'error', $message );
	}

	/**
	 * 不改变运行行为的配置警告；由调用方按 debug 开关决定是否记录。
	 * @param string $message 警告描述
	 * @return void 无返回值
	 */
	public static function warning( string $message ): void {
		static::write( 'warning', $message );
	}

	/**
	 * PHP 非致命错误：由 ErrorHandler 转发，severity 同时记名称与数值。
	 * @param int $severity 错误级别
	 * @param string $message 错误描述
	 * @param string $file 文件
	 * @param int $line 行号
	 * @return void 无返回值
	 */
	public static function phpError( int $severity, string $message, string $file, int $line ): void {
		$detail = 'Type: ' . static::severityName( $severity ) . ' (' . $severity . ')'
			. '; Message: ' . $message . '; File: ' . $file . '; Line: ' . $line . ';';

		static::write( 'php', $detail );
	}

	/**
	 * 异常与致命错误：带类名、位置与调用栈，避免只剩一句消息无法定位。
	 * @param Throwable $e 异常对象
	 * @param string $category 日志类别
	 * @return void 无返回值
	 */
	public static function exception( Throwable $e, string $category = 'exception' ): void {
		$detail = 'Type: ' . get_class( $e )
			. '; Message: ' . $e->getMessage()
			. '; File: ' . $e->getFile() . '; Line: ' . $e->getLine() . ';';
		$trace = $e->getTraceAsString();

		if ( $trace !== '' ) {
			$detail .= PHP_EOL . 'Trace: ' . $trace;
		}

		static::write( $category, $detail );
	}

	/**
	 * 超过阈值的 SQL 才落盘，耗时由调用方以毫秒传入。
	 * @param string $sql SQL 语句
	 * @param float $durationMs 耗时毫秒
	 * @return void 无返回值
	 */
	public static function slowQuery( string $sql, float $durationMs ): void {
		if ( $durationMs < static::SLOW_QUERY_MS ) {
			return;
		}

		static::write( 'slow', sprintf( '%.1fms %s', $durationMs, $sql ) );
	}

	/**
	 * 统一加时间戳、级别与请求上下文；按类别派生文件，写失败就丢弃，不写系统日志。
	 * @param string $category 日志类别
	 * @param string $message 日志正文
	 * @return void 无返回值，写失败直接丢弃
	 */
	private static function write( string $category, string $message ): void {
		$line = '[' . date( 'Y-m-d H:i:s' ) . '] ' . strtoupper( $category ) . ' ' . $message;

		if ( static::$context !== '' ) {
			$line .= PHP_EOL . static::$context;
		}
		$line .= PHP_EOL . PHP_EOL;

		@error_log( $line, 3, static::fileFor( $category ) );
	}

	/**
	 * 日志目录按项目根目录解析，类别名即文件名；目录不存在自动创建。
	 * 子目录创建失败时退回项目根目录，始终留在项目内，不写系统日志。
	 * @param string $category 日志类别
	 * @return string 日志文件相对路径
	 */
	private static function fileFor( string $category ): string {
		$dir = static::DIR;

		if ( ! str_starts_with( $dir, '/' ) ) {
			$dir = dirname( __DIR__, 2 ) . DIRECTORY_SEPARATOR . $dir;
		}

		if ( ! is_dir( $dir ) && @mkdir( $dir, 0775, true ) === false ) {
			$dir = dirname( __DIR__, 2 );
		}

		return $dir . DIRECTORY_SEPARATOR . $category . '.log';
	}

	/**
	 * @param int $severity PHP 错误级别
	 * @return string 错误级别的可读名称
	 */
	private static function severityName( int $severity ): string {
		return match ( $severity ) {
			E_ERROR             => 'E_ERROR',
			E_WARNING           => 'E_WARNING',
			E_PARSE             => 'E_PARSE',
			E_NOTICE            => 'E_NOTICE',
			E_CORE_ERROR        => 'E_CORE_ERROR',
			E_CORE_WARNING      => 'E_CORE_WARNING',
			E_COMPILE_ERROR     => 'E_COMPILE_ERROR',
			E_COMPILE_WARNING   => 'E_COMPILE_WARNING',
			E_USER_ERROR        => 'E_USER_ERROR',
			E_USER_WARNING      => 'E_USER_WARNING',
			E_USER_NOTICE       => 'E_USER_NOTICE',
			E_STRICT            => 'E_STRICT',
			E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
			E_DEPRECATED        => 'E_DEPRECATED',
			E_USER_DEPRECATED   => 'E_USER_DEPRECATED',
			default             => 'E_UNKNOWN',
		};
	}
}
