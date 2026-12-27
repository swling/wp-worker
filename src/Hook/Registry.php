<?php
declare( strict_types=1 );

namespace App\Hook;

use App\Logging\Logger;
use LogicException;
use Throwable;

/**
 * action 与 filter 共用的回调注册表。
 *
 * 与 WordPress 一致：两者共用标签、优先级与 acceptedArgs 语义，区别只在调用方式——
 * filter 把回调返回值交回调用方继续参与流程，action 在固定节点执行通知、上报等附加处理。
 * 为适配 worker 常驻进程，注册表在首个请求开始后锁定，避免回调跨请求累积。
 */
final class Registry {
	/**
	 * 回调表：标签 => 优先级 => 回调列表。
	 *
	 * @var array<string, array<int, list<array{callback: callable, args: int, id: string}>>>
	 */
	private static array $callbacks = array();

	private static bool $locked = false;

	/**
	 * 注册回调；action 与 filter 走同一入口，acceptedArgs 决定传参数量。
	 * @param string $tag 钩子标签
	 * @param callable $callback 回调函数
	 * @param int $priority 优先级，越小越先执行
	 * @param int $acceptedArgs 传递给回调的参数个数
	 * @return void 无返回值，请求开始后注册抛 LogicException
	 */
	public static function add( string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1 ): void {
		static::assertUnlocked();

		static::$callbacks[ $tag ][ $priority ][] = array(
			'callback' => $callback,
			'args'     => max( 1, $acceptedArgs ),
			'id'       => static::callbackId( $callback ),
		);
	}

	/**
	 * 移除指定标签、优先级下的回调；返回是否移除成功。
	 * @param string $tag 钩子标签
	 * @param callable $callback 注册的回调标识
	 * @param int $priority 注册时的优先级
	 * @return bool 是否成功移除该回调
	 */
	public static function remove( string $tag, callable $callback, int $priority = 10 ): bool {
		static::assertUnlocked();

		if ( ! isset( static::$callbacks[ $tag ][ $priority ] ) ) {
			return false;
		}

		$id      = static::callbackId( $callback );
		$removed = false;

		foreach ( static::$callbacks[ $tag ][ $priority ] as $index => $entry ) {
			if ( $entry['id'] !== $id ) {
				continue;
			}

			unset( static::$callbacks[ $tag ][ $priority ][ $index ] );
			$removed = true;
		}

		return $removed;
	}

	/**
	 * 依次执行 filter 回调，上一个回调的返回值作为下一个的输入；没有回调时原样返回。
	 *
	 * 回调异常不捕获：调用方需要确定的返回值，出错应按 500 暴露。
	 * @param string $tag 钩子标签
	 * @param mixed $value 待过滤的值
	 * @param mixed ...$args 传给回调的附加参数
	 * @return mixed 依次经过所有 filter 后的值
	 */
	public static function apply( string $tag, mixed $value, mixed ...$args ): mixed {
		if ( ! isset( static::$callbacks[ $tag ] ) ) {
			return $value;
		}

		$priorities = static::$callbacks[ $tag ];

		// 锁定后各标签的优先级已排好序，无需每次调用重复 ksort。
		if ( ! static::$locked ) {
			ksort( $priorities );
		}

		foreach ( $priorities as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$value = $entry['callback']( $value, ...array_slice( $args, 0, $entry['args'] - 1 ) );
			}
		}

		return $value;
	}

	/**
	 * 执行 action 回调：参数从第一个开始传，返回值不参与任何流程。
	 *
	 * 单个回调抛异常只记日志，避免外部回调异常打断请求；其余回调继续执行。
	 * @param string $tag 钩子标签
	 * @param mixed ...$args 传给回调的参数
	 * @return void 无返回值，忽略回调返回值
	 */
	public static function doAction( string $tag, mixed ...$args ): void {
		if ( ! isset( static::$callbacks[ $tag ] ) ) {
			return;
		}

		$priorities = static::$callbacks[ $tag ];

		// 锁定后各标签的优先级已排好序，无需每次调用重复 ksort。
		if ( ! static::$locked ) {
			ksort( $priorities );
		}

		foreach ( $priorities as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				try {
					$entry['callback']( ...array_slice( $args, 0, $entry['args'] ) );
				} catch ( Throwable $e ) {
					Logger::exception( $e );
				}
			}
		}
	}

	/**
	 * 首个请求开始时锁定注册：worker 模式下 default-hooks.php 只在启动期加载，
	 * 请求里注册会让回调泄漏到后续请求。
	 * @return void 无返回值，锁定后不可再注册或移除
	 */
	public static function lock(): void {
		static::$locked = true;

		// 锁定后回调表不再变化，预先按优先级排好，后续 apply/doAction 直接遍历。
		foreach ( static::$callbacks as &$priorities ) {
			ksort( $priorities );
		}
		unset( $priorities );
	}

	/**
	 * @return void 无返回值，已锁定则抛 LogicException
	 */
	private static function assertUnlocked(): void {
		if ( static::$locked ) {
			throw new LogicException( '钩子只能在请求处理开始前注册；worker 模式下请写在根目录 default-hooks.php。' );
		}
	}

	/**
	 * 回调唯一标识：字符串与静态方法用全名，对象与闭包用实例 ID。
	 * @param callable $callback 回调函数
	 * @return string 回调的唯一标识字符串
	 */
	private static function callbackId( callable $callback ): string {
		if ( is_array( $callback ) ) {
			$target = $callback[0];
			$id     = is_object( $target ) ? (string) spl_object_id( $target ) : (string) $target;

			return $id . '::' . $callback[1];
		}

		if ( is_object( $callback ) ) {
			return (string) spl_object_id( $callback );
		}

		return $callback;
	}
}
