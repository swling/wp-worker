<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Logging\Logger;
use InvalidArgumentException;

/**
 * 表级缓存失效入口。主调用方是 Row 基类的写方法：数据改动成功后按所在表递增代际。
 *
 * 也兼容本机其它代码 require bootstrap.php 后手动调用（早期只读阶段留给外部的路径）。
 * 只递增代际键，不删除缓存正文、不主动回填；下一次查询发现代际变化后自然 miss，
 * 重新查库写入新缓存。本项目不监听 WordPress 钩子，也不提供 HTTP 通知接口。
 * 前缀取自当前请求已配置的域名，多域名各走自己的库；递增经 CacheBackend 接口完成。
 */
final class Invalidator {
	/**
	 * 递增表级代际使该表的所有缓存失效；后端未启用或不可用时静默返回。
	 *
	 * 单条查询不走查询缓存，只有列表等声明了 cacheTables() 的查询会被失效，
	 * 因此不需要按记录 ID 区分粒度；行级精确持久缓存由 Row 写库时按身份键删除。
	 * 写入失败只记日志，不抛给调用方。
	 *
	 * @param string $table 表名，不带 wp_ 前缀；只做 trim，不校验格式、不设白名单。
	 * @return void 无返回值，递增该表的代际
	 * @throws InvalidArgumentException 表名为空时中断。
	 */
	public static function invalidate( string $table ): void {
		$table = trim( $table );

		if ( $table === '' ) {
			throw new InvalidArgumentException( '表名不能为空' );
		}

		$backend = CacheBackendFactory::current();

		if ( $backend === null ) {
			return;
		}

		try {
			$backend->change( GenerationKeys::table( CacheBackendFactory::prefix(), $table ), 1, false );
		} catch ( CacheBackendException $e ) {
			Logger::error( '缓存失效失败：' . $e->getMessage() );
		}
	}
}
