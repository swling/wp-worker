<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Config;
use JsonException;
use Redis;
use RedisException;

/**
 * 查询缓存：代际键（generation key）方案，只缓存 QueryApi 的成功读结果，
 * 且只有声明了 cacheTables() 的查询类（如列表接口）才走缓存。
 *
 * 读取流程：
 *   QueryApi::execute() -> remember() -> MGET 代际键 -> 代际值参与拼正文键 -> GET 正文。
 *   命中直接返回；未命中则执行 query() 查库并 SETEX 回填。
 * 失效流程：
 *   Invalidator 只 INCR 代际键，不删正文；代际值变化后旧正文键不再被命中，
 *   旧正文等 TTL 到期自然回收，因此不需要扫描或删除缓存键。
 *
 * 未声明依赖表、Redis 未启用、连接失败或读写异常时一律 bypass（直接查库），
 * 查询接口保持可用。连接由本实例懒加载并在 worker 请求间复用；
 * 状态由 resetStats() 每请求重置。
 */
final class Cache {
	private const JITTER_PERCENT = 10;

	private readonly Config $config;

	/** 懒加载的 Redis 连接；null 表示尚未建立，或上次读写失败后已丢弃待重建。 */
	private ?Redis $redis = null;

	/**
	 * 本次请求的缓存状态，随响应 meta 输出。
	 *
	 * disabled：Redis 未启用或扩展缺失；bypass：接口未声明缓存表或本次绕过缓存直查库；
	 * hit：命中缓存；miss：未命中并已回填。
	 *
	 * @var array<string, string>
	 */
	private array $meta = array( 'cache' => 'disabled' );

	public function __construct( Config $config ) {
		$this->config = $config;
	}

	/**
	 * 每请求开始时重置命中统计；Redis 连接本身保留，不在请求间重建。
	 */
	public function resetStats(): void {
		$this->meta = array( 'cache' => 'disabled' );
	}

	/**
	 * @return array<string, string>
	 */
	public function meta(): array {
		return $this->meta;
	}

	/**
	 * 读取缓存；未命中或不可用时执行 $loader 查库，成功结果回填。
	 *
	 * 被 QueryApi::execute() 调用：$tables 来自 cacheTables()，$class 是当前接口类，
	 * 两者连同 $input 共同决定缓存键，避免不同接口或参数串键。
	 * $tables 为空（单条查询默认如此）时不走缓存，直接执行 $loader。
	 * $ttl 来自接口的 cacheTtl()，null 时用全局配置；不参与缓存键，只影响写入时长。
	 * $loader 抛 HttpException 时不会回填，404 等错误结果不会被缓存。
	 *
	 * @param array<int, string>              $tables 依赖的表名（不含 wp_）；空数组表示不缓存，直接查库。
	 * @param string                          $class  接口类名，参与缓存键计算。
	 * @param array<string, mixed>            $input  规范化后的查询参数，参与缓存键计算。
	 * @param ?int                            $ttl    本接口的缓存秒数；null 表示使用全局配置。
	 * @param callable(): array<string, mixed> $loader 未命中时执行的查询回调，即子类的 query()。
	 * @return array<string, mixed> 查询结果；本次状态写入 meta（hit / miss / bypass）。
	 */
	public function remember( array $tables, string $class, array $input, ?int $ttl, callable $loader ): array {
		if ( $tables === array() ) {
			$this->meta = array( 'cache' => 'bypass' );
			return $loader();
		}

		$redis = $this->connection();

		if ( $redis === null ) {
			$this->meta = array( 'cache' => 'bypass' );
			return $loader();
		}

		try {
			$generations = $this->generationValues( $redis, $tables );
			$key         = GenerationKeys::cache( $this->config->redisPrefix, $class, $input, $generations );
			$cached      = $redis->get( $key );

			if ( is_string( $cached ) ) {
				$decoded = json_decode( $cached, true );

				if ( is_array( $decoded ) ) {
					$this->meta = array( 'cache' => 'hit' );
					return $decoded;
				}
			}

			$this->meta = array( 'cache' => 'miss' );
			$data       = $loader();
			$payload    = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );

			$redis->setex( $key, $this->ttl( $ttl ), $payload );

			return $data;
		} catch ( RedisException | JsonException $e ) {
			$this->meta  = array( 'cache' => 'bypass' );
			$this->redis = null;
			error_log( '缓存读写失败：' . $e->getMessage() );
			return $loader();
		}
	}

	/**
	 * 取得连接：首次调用时创建，之后复用；不可用时返回 null 走 bypass。
	 *
	 * @return ?Redis 可用连接，或 null。
	 */
	private function connection(): ?Redis {
		if ( $this->redis === null ) {
			$this->redis = RedisFactory::create( $this->config );
		}

		return $this->redis;
	}

	/**
	 * 一次 MGET 取出本接口依赖的全部表级代际值，避免逐键往返。
	 *
	 * 代际键不存在时按 0 处理，保证首次查询也能算出稳定的缓存键。
	 *
	 * @param array<int, string> $tables 依赖的表名。
	 * @return array<string, int> 代际键名 => 当前代际值。
	 */
	private function generationValues( Redis $redis, array $tables ): array {
		$keys = array();

		foreach ( $tables as $table ) {
			$keys[] = GenerationKeys::table( $this->config->redisPrefix, $table );
		}

		$values = $redis->mGet( $keys );

		if ( ! is_array( $values ) ) {
			$values = array();
		}

		$generations = array();

		foreach ( $keys as $index => $key ) {
			$value = $values[ $index ] ?? 0;

			$generations[ $key ] = is_numeric( $value ) ? (int) $value : 0;
		}

		return $generations;
	}

	/**
	 * 基础 TTL 加 ±10% 随机抖动，避免同一批键同时过期造成雪崩。
	 *
	 * @param ?int $base 本接口指定的秒数；null 时用 config.php 的全局值。
	 * @return int 本次写入的实际秒数，最小为 1。
	 */
	private function ttl( ?int $base ): int {
		$base  = $base ?? $this->config->cacheTtl;
		$delta = random_int( -static::JITTER_PERCENT, static::JITTER_PERCENT );

		return max( 1, $base + (int) round( $base * $delta / 100 ) );
	}
}
