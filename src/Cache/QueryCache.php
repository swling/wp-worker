<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Cache\Backend\CacheBackend;
use App\Cache\Backend\CacheBackendException;
use App\Cache\Backend\CacheBackendFactory;
use App\Cache\ObjectCache;
use App\Logging\Logger;
use JsonException;

/**
 * 查询缓存：按表代际键失效，只缓存 QueryApi 的成功读结果，
 * 且只有声明了 cacheTables() 的查询类（如列表接口）才走缓存。
 *
 * 读取流程：
 *   QueryApi::execute() -> getOrLoad() -> MGET 代际键 -> 代际值参与拼正文键 -> GET 正文。
 *   命中直接返回；未命中则执行 query() 查库并 SETEX 回填。
 * 失效流程：
 *   Invalidator 只 INCR 代际键，不删正文；代际值变化后旧正文键不再被命中，
 *   旧正文等 TTL 到期自然回收，因此不需要扫描或删除缓存键。
 *
 * 实例由 QueryApi 按需创建，不参与 Application 装配。请求级统计用静态属性保存，
 * 由 Application 每请求 resetStats() 重置，buildMeta() 通过 meta() 读取。
 * 未声明依赖表或后端不可用时直接查库，查询接口保持可用；持久化读写经 CacheBackend
 * 接口，与其它缓存入口共用同一份后端实现。
 */
final class QueryCache {
	/**
	 * 本次请求的查询缓存状态，以 meta.query_cache 随响应输出。层状态与 ObjectCache::meta() 的 status 共用同一套口径：
	 *
	 * off：持久层关闭（cache.enabled 为 false、扩展缺失或全局 cache.ttl 非正数）；
	 * degraded：后端已启用但连不上或读写失败，会记错误日志；
	 * skipped：持久层可用但本接口不缓存（cacheTables() 为空或接口级 cacheTtl() 非正数）；
	 * none：本请求未走查询缓存层（Action / Endpoint / 单条查询 / Health / 错误响应）；
	 * hit：命中缓存；miss：未命中并已回填。
	 *
	 * 请求级状态放在静态属性上，是因为 Application 不持有 QueryCache 实例、却要在
	 * buildMeta() 读取状态。由 Application::handle() 每请求 resetStats() 重置，
	 * 当前 FrankenPHP worker 同步处理请求（一次一个）不会串请求；若将来改为
	 * 协程 / 异步 worker，必须改为请求级实例状态，否则 meta 会交叉污染。
	 *
	 * @var array<string, string>
	 */
	private static array $meta = array( 'query_cache' => 'none' );

	/**
	 * 每请求开始时重置命中统计；后端连接由各实现持有，不在此重建。
	 * @return void 无返回值，清空请求级命中统计
	 */
	public static function resetStats(): void {
		static::$meta = array( 'query_cache' => 'none' );
	}

	/**
	 * @return array<string, string>
	 */
	public static function meta(): array {
		return static::$meta;
	}

	/**
	 * 读取缓存；未命中或不可用时执行 $loader 查库，成功结果回填。
	 *
	 * 被 QueryApi::execute() 调用：$tables 来自 cacheTables()，$class 是当前接口类，
	 * 两者连同 $queryArgs 共同决定缓存键，避免不同接口或参数串键。
	 * $tables 为空（单条查询默认如此）时不走缓存，直接执行 $loader。
	 * $ttl 来自接口的 cacheTtl()，null 时用全局配置；非正数时不读不写，完全绕过缓存。
	 * 正值不参与缓存键，只影响写入时长。
	 * $loader 抛 HttpException 时不会回填，404 等错误结果不会被缓存。
	 * 读缓存失败只查一次库；写缓存失败时数据已拿到，直接返回，不重复查库。
	 *
	 * @param array<int, string>                $tables     依赖的表名（不含 wp_）；空数组表示不缓存，直接查库。
	 * @param string                            $class      接口类名，参与缓存键计算。
	 * @param array<string, mixed>              $queryArgs  规范化后的查询参数，参与缓存键计算。
	 * @param ?int                              $ttl        本接口的缓存秒数；null 表示使用全局配置，非正数表示关闭。
	 * @param callable(): array<string, mixed>  $loader     未命中时执行的查询回调，即子类的 query()。
	 * @param bool                              $recordMeta 是否把本次状态写入响应 meta；内部配置读取传 false。
	 * @return array<string, mixed> 查询结果；本次状态写入 meta（hit / miss / skipped / off / degraded）。
	 */
	public function getOrLoad( array $tables, string $class, array $queryArgs, ?int $ttl, callable $loader, bool $recordMeta = true ): array {
		// 与 ObjectCache::getPersistentBackend() 同口径：全局 TTL 非正或后端未启用，持久层整体关闭。
		$backend = CacheBackendFactory::current();

		if ( CacheBackendFactory::defaultTtl() <= 0 || $backend === null ) {
			static::recordMeta( 'off', $recordMeta );
			return $loader();
		}

		if ( $tables === array() ) {
			static::recordMeta( 'skipped', $recordMeta );
			return $loader();
		}

		$baseTtl = $ttl ?? CacheBackendFactory::defaultTtl();

		// 接口级 TTL 非正数只关闭本接口，持久层仍可用，区别于全局关闭的 off。
		if ( $baseTtl <= 0 ) {
			static::recordMeta( 'skipped', $recordMeta );
			return $loader();
		}

		try {
			$generations = $this->generationValues( $backend, $tables );
			$resolved    = array();
			foreach ( $generations as $name => $value ) {
				if ( $value === null ) {
					static::recordMeta( 'degraded', $recordMeta );
					return $loader();
				}
				$resolved[ $name ] = $value;
			}
			$key    = GenerationKeys::cache( CacheBackendFactory::prefix(), $class, $queryArgs, $resolved );
			$cached = $backend->get( $key );

			if ( is_string( $cached ) ) {
				$decoded = json_decode( $cached, true );

				if ( is_array( $decoded ) ) {
					static::recordMeta( 'hit', $recordMeta );
					return $decoded;
				}
			}
		} catch ( CacheBackendException | JsonException $e ) {
			static::recordMeta( 'degraded', $recordMeta );
			Logger::error( 'Query cache read failed: ' . $e->getMessage() );
			return $loader();
		}

		static::recordMeta( 'miss', $recordMeta );
		$data = $loader();

		// 写入失败只影响本次缓存，数据已在手上，不重复查库。
		try {
			$payload = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
			$backend->set( $key, $payload, ObjectCache::getTtlWithJitter( $baseTtl ), null );
		} catch ( CacheBackendException | JsonException $e ) {
			static::recordMeta( 'degraded', $recordMeta );
			Logger::error( 'Query cache write failed: ' . $e->getMessage() );
		}

		return $data;
	}

	/**
	 * 记录查询缓存状态；内部读取传 false 时不改写响应 meta。
	 * @param string $state 缓存状态
	 * @param bool   $recordMeta 是否写入
	 * @return void 无返回值
	 */
	private static function recordMeta( string $state, bool $recordMeta ): void {
		if ( $recordMeta ) {
			static::$meta = array( 'query_cache' => $state );
		}
	}

	/**
	 * 一次批量读取本接口依赖的全部表级代际值，避免逐键往返。
	 *
	 * 代际键不存在时按 0 处理，保证首次查询也能算出稳定的缓存键；
	 * 代际值非数字时返回 null，与 Invalidator::getTableGeneration() 口径一致，
	 * 调用方据此跳过缓存，避免后端短暂故障时命中旧代际的脏数据。
	 *
	 * @param CacheBackend       $backend 持久化后端。
	 * @param array<int, string> $tables  依赖的表名。
	 * @return array<string, ?int> 代际键名 => 当前代际值；异常为 null。
	 */
	private function generationValues( CacheBackend $backend, array $tables ): array {
		$keys = array();

		foreach ( $tables as $table ) {
			$keys[] = GenerationKeys::table( CacheBackendFactory::prefix(), $table );
		}

		$values      = $backend->getMultiple( $keys );
		$generations = array();

		foreach ( $keys as $key ) {
			$value = $values[ $key ] ?? false;

			if ( in_array( $value, array( false, null, '' ), true ) ) {
				$generations[ $key ] = 0;
				continue;
			}

			if ( is_numeric( $value ) ) {
				$generations[ $key ] = (int) $value;
				continue;
			}

			Logger::error( 'Invalid table generation value for key: ' . $key );
			$generations[ $key ] = null;
		}

		return $generations;
	}
}
