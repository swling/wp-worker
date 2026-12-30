<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Cache\Backend\CacheBackendException;
use App\Cache\Backend\CacheBackendFactory;
use App\Logging\Logger;
use InvalidArgumentException;

/**
 * 表级缓存失效入口，提供两个层次：
 * - incrementTableGeneration() 供 Row 写库后递增代际，行级缓存键仍由 RowObjectCache 逐条删除；
 * - invalidate() 供本机其它 PHP 进程 require bootstrap.php 后手动调用，除递增代际外还清空该表的行级缓存。
 *
 * 正文键包含表代际值，递增后自然不再命中，旧正文等 TTL 回收；请求内缓存不参与代际键，
 * 需按组清空，保证同请求写后读不脏。本项目不监听 WordPress 钩子，也不提供 HTTP 通知接口。
 * 前缀取自当前请求已配置的域名，多域名各走自己的库；递增经 CacheBackend 接口完成。
 */
final class Invalidator {
	/**
	 * 递增表级代际使该表依赖代际的缓存失效，并清掉请求内的多行结果缓存。
	 *
	 * Row 写库后调用本方法，行级缓存由 RowObjectCache 根据旧行与新行算出身份键逐条删除，
	 * 避免每次单行写都扫描整组行级键。外部改库后请改调 invalidate()。
	 * 递增失败只记日志，并让本请求跳过该表的多行结果缓存，避免读到旧正文。
	 *
	 * @param string $table 表名，不带 wp_ 前缀；只做 trim，不校验格式、不设白名单。
	 * @return void 无返回值，递增该表的代际
	 * @throws InvalidArgumentException 表名为空时中断。
	 */
	public static function incrementTableGeneration( string $table ): void {
		$table = trim( $table );

		if ( $table === '' ) {
			throw new InvalidArgumentException( 'Table name cannot be empty' );
		}

		ObjectCache::flushRuntimeGroup( 'select:' . $table );

		$backend = ObjectCache::getPersistentBackend();

		if ( $backend === null ) {
			return;
		}

		$name = GenerationKeys::table( CacheBackendFactory::prefix(), $table );

		try {
			$generation = $backend->change( $name, 1, false );
			$value      = $generation === false ? null : $generation;
			ObjectCache::setRuntime( $name, ObjectCache::GENERATION_GROUP, $value );
		} catch ( CacheBackendException $e ) {
			Logger::error( 'Failed to increment table generation: ' . $e->getMessage() );
			ObjectCache::setRuntime( $name, ObjectCache::GENERATION_GROUP, null );
		}
	}

	/**
	 * 外部改库后的全表失效入口：递增代际并清空该表行级精确缓存。
	 *
	 * 行级键不含表代际，外部进程算不出受到影响的具体键，因此按 row:表名 前缀整组清空；
	 * 本方法面向低频的外部失效，Row 内部写路径仍走精确删除加 incrementTableGeneration()。
	 *
	 * @param string $table 表名，不带 wp_ 前缀；只做 trim，不校验格式、不设白名单。
	 * @return void 无返回值。
	 * @throws InvalidArgumentException 表名为空时中断。
	 */
	public static function invalidate( string $table ): void {
		$table = trim( $table );
		static::incrementTableGeneration( $table );
		ObjectCache::flushGroup( 'row:' . $table );
	}

	/**
	 * 读取表当前代际值，参与 Row::select() 的多行结果缓存键。
	 *
	 * 每请求每表只从后端读一次，结果存在 ObjectCache 的请求内缓存中，随 RequestState::reset() 清空；
	 * 持久层关闭或未初始化代际键时返回 0；读取失败或代际值异常时返回 null，
	 * 调用方据此跳过多行结果缓存，避免后端短暂故障时命中旧代际的脏数据。
	 *
	 * @param string $table 表名，不带 wp_ 前缀。
	 * @return ?int 当前代际值；不可用时为 null。
	 * @throws InvalidArgumentException 表名为空时中断。
	 */
	public static function getTableGeneration( string $table ): ?int {
		$table = trim( $table );

		if ( $table === '' ) {
			throw new InvalidArgumentException( 'Table name cannot be empty' );
		}

		$backend = ObjectCache::getPersistentBackend();

		if ( $backend === null ) {
			return 0;
		}

		$name   = GenerationKeys::table( CacheBackendFactory::prefix(), $table );
		$found  = false;
		$cached = ObjectCache::getRuntime( $name, ObjectCache::GENERATION_GROUP, $found );

		if ( $found ) {
			return is_int( $cached ) ? $cached : null;
		}

		try {
			$value = $backend->get( $name );
		} catch ( CacheBackendException $e ) {
			Logger::error( 'Failed to read table generation: ' . $e->getMessage() );
			ObjectCache::setRuntime( $name, ObjectCache::GENERATION_GROUP, null );
			return null;
		}

		if ( ! is_string( $value ) || $value === '' ) {
			ObjectCache::setRuntime( $name, ObjectCache::GENERATION_GROUP, 0 );
			return 0;
		}

		if ( preg_match( '/^\d+$/', $value ) !== 1 ) {
			ObjectCache::setRuntime( $name, ObjectCache::GENERATION_GROUP, null );
			return null;
		}

		$generation = (int) $value;
		ObjectCache::setRuntime( $name, ObjectCache::GENERATION_GROUP, $generation );

		return $generation;
	}
}
