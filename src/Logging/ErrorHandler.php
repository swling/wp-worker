<?php
declare( strict_types=1 );

namespace App\Logging;

use App\Config;
use ErrorException;
use Throwable;

/**
 * 接管 PHP 自身的错误与异常，统一交给 Logger 落盘。
 *
 * 参考 wnd-frontend 的 Wnd_Error_Handler：set_error_handler 覆盖 warning / notice，
 * set_exception_handler 覆盖漏网异常，shutdown 函数补获无法捕获的致命错误。
 * 启动时安装一次即可，不随每请求重复注册；落盘路径与阈值由 Logger 内部约定。
 *
 * 与 Wnd 不同：不向响应输出错误正文，本服务的响应由 Application 统一组装。
 */
final class ErrorHandler {
	/** @var array<int, int> */
	private const FATAL_TYPES = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR );

	private function __construct() {
	}

	/**
	 * 启动时安装：debug 决定 PHP 是否显示错误，非 debug 下一律关闭。
	 * @param Config $config 应用配置
	 * @return void 无返回值，仅在启动时安装一次
	 */
	public static function install( Config $config ): void {
		ini_set( 'display_errors', $config->debug ? '1' : '0' );
		error_reporting( E_ALL );

		register_shutdown_function( array( static::class, 'checkForFatal' ) );
		set_error_handler( array( static::class, 'logPhpError' ) );
		set_exception_handler( array( static::class, 'logException' ) );
	}

	/**
	 * @param int $severity 错误级别
	 * @param string $message 错误描述
	 * @param string $file 文件
	 * @param int $line 行号
	 * PHP warning / notice 等：被 @ 抑制的错误不记录，其余返回 true 交给 Logger 处理。
	 * @return bool 是否交给 PHP 内置错误处理器继续处理
	 */
	public static function logPhpError( int $severity, string $message, string $file, int $line ): bool {
		if ( ( error_reporting() & $severity ) === 0 ) {
			return false;
		}

		Logger::phpError( $severity, $message, $file, $line );

		return true;
	}

	/**
	 * 漏网的未捕获异常：已由 Application 捕获的异常不走这里，但仍需兜底。
	 * @param Throwable $e 异常对象
	 * @return void 无返回值
	 */
	public static function logException( Throwable $e ): void {
		Logger::exception( $e );
	}

	/**
	 * 致命错误无法被 set_error_handler 捕获，只能在 shutdown 阶段补记。
	 * @return void 无返回值，检测到致命错误时补记日志
	 */
	public static function checkForFatal(): void {
		$error = error_get_last();

		if ( ! is_array( $error ) || ! in_array( (int) ( $error['type'] ?? 0 ), static::FATAL_TYPES, true ) ) {
			return;
		}

		Logger::exception(
			new ErrorException(
				(string) ( $error['message'] ?? '' ),
				0,
				(int) ( $error['type'] ?? 0 ),
				(string) ( $error['file'] ?? '' ),
				(int) ( $error['line'] ?? 0 )
			),
			'fatal'
		);
	}
}
