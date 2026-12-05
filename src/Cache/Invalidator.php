<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Config;
use App\Logging\Logger;
use InvalidArgumentException;
use RedisException;

/**
 * 对外的缓存失效入口：本机任意 PHP 代码 require bootstrap.php 后即可调用。
 *
 * 只 INCR 代际键，不删除缓存正文、不主动回填；下一次查询发现代际变化后自然 miss，
 * 重新查库写入新缓存。何时调用由调用方决定，本项目不监听 WordPress 钩子，
 * 也不提供 HTTP 通知接口。
 */
final class Invalidator {
	/**
	 * 递增表级代际使该表的所有缓存失效；Redis 未启用或不可用时静默返回。
	 *
	 * 单条查询不走缓存，只有列表等声明了 cacheTables() 的查询会被失效，
	 * 因此不需要按记录 ID 区分粒度。每次调用新建短连接并在 finally 关闭；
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

		$config = Config::fromFile();
		$redis  = RedisFactory::create( $config );

		if ( $redis === null ) {
			return;
		}

		try {
			$redis->incr( GenerationKeys::table( $config->redisPrefix, $table ) );
		} catch ( RedisException $e ) {
			Logger::error( '缓存失效失败：' . $e->getMessage() );
		} finally {
			$redis->close();
		}
	}
}
