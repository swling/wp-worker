<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Cache\Backend\CacheBackend;
use App\Cache\Backend\CacheBackendException;
use App\Cache\Backend\CacheBackendFactory;
use App\Logging\Logger;

/**
 * WordPress object cache 兼容层，持久部分委托给可替换的缓存后端。
 *
 * 由 src/Function/cache.php 的全局 wp_cache_* 函数调用，让不加载 WordPress 核心的
 * 旧代码也能复用对象缓存 API。持久化读写经 CacheBackend 接口，默认由 RedisBackend
 * 实现、CacheBackendFactory 选择；后端不可用时退化为只读写请求内缓存，不抛异常。
 *
 * 请求内缓存：$runtime 以完整缓存键名为键、解码后的值为值，作为访问持久化后端前的第一层缓存，
 * 命中不再访问后端；get 未命中时读后端并回填，set / delete 同步更新两层，保证同一
 * 请求内立即可见。Application::handle() 每请求调用 resetRuntime() 清空，worker 下不跨
 * 请求残留。$force 为 true 时绕过请求内缓存直读后端。后端未启用或 cache.ttl 非正时整个持久层
 * 关闭，对象缓存自动退化为只读写请求内缓存，写后失效由调用方精确 delete / flushGroup 完成。
 * 任一后端操作抛异常时本请求立即降级为仅请求内缓存（$degraded），避免失效失败的键在后续读中
 * 从后端回灌；该状态随 resetRuntime() 清空。读写命中统计（$stats）同随 resetRuntime() 清空，
 * 由 meta() 输出供 Application 写入 meta.object_cache。
 * setRuntime() / getRuntime() 供 Invalidator 缓存表级代际使用，不碰持久化层，也不计入统计。
 *
 * 键格式：前缀 + obj: + group + : + key，group / key 均做 rawurlencode，避免分隔符冲突。
 * 值格式：整数直接存十进制字符串，其余存 s:serialize(任意值)；整数裸存便于后端
 * 直接增减，同时不会与始终带 s: 前缀的序列化值混淆。
 */
final class ObjectCache {
	/** 请求内表代际缓存组名，供 Invalidator 复用请求级生命周期。 */
	public const GENERATION_GROUP = 'gen';

	/** 写入 TTL 的随机抖动幅度（±10%），避免同批键同时过期集中回源。 */
	private const JITTER_PERCENT = 10;

	/**
	 * 请求内缓存：完整缓存键名 => 解码后的值。
	 *
	 * 用 array_key_exists 判断命中，以便区分“存了 false”和“未命中”。
	 * 请求级状态，由 Application::handle() 每请求调用 resetRuntime() 清空。
	 *
	 * @var array<string, mixed>
	 */
	private static array $runtime = array();

	/**
	 * 本请求是否因后端异常而降级为仅请求内缓存；随 resetRuntime() 复位。
	 */
	private static bool $degraded = false;

	/**
	 * 本请求对象缓存统计，供响应 meta 观察 Row / Rows 等缓存层的命中情况。
	 *
	 * runtime 记请求内 L1 命中，backend 记持久化后端命中，miss 记未命中，write 记写入成功次数；
	 * groups 按缓存组名记同样四项明细，可直接看到 row:表名、select:表名与 Rows 身份组。
	 * 请求级状态，随 resetRuntime() 清空；setRuntime / getRuntime 的代际值不计入。
	 *
	 * @var array<string, mixed>
	 */
	private static array $stats = array(
		'runtime' => 0,
		'backend' => 0,
		'miss'    => 0,
		'write'   => 0,
		'groups'  => array(),
	);

	/**
	 * 清空请求内缓存、降级标记与统计；持久化后端不受影响。
	 *
	 * 每请求开头由 Application 调用，worker 下不跨请求残留。
	 * @return void 无返回值，清空请求级缓存
	 */
	public static function resetRuntime(): void {
		static::$runtime  = array();
		static::$degraded = false;
		static::$stats    = array(
			'runtime' => 0,
			'backend' => 0,
			'miss'    => 0,
			'write'   => 0,
			'groups'  => array(),
		);
	}

	/**
	 * 返回本请求对象缓存统计，供 Application::buildMeta() 写入 meta.object_cache。
	 *
	 * status 与 QueryCache 共用同一套层状态口径：active（持久层可用，QueryCache 进一步用 hit / miss 表达结果）、
	 * off（未启用或全局 cache.ttl 非正）、degraded（后端异常降级）；
	 * $withGroups 为 true 时附带各组明细，供 debug 模式排查具体哪张表或哪个组命中。
	 *
	 * @param bool $withGroups 是否附带按缓存组拆分的明细。
	 * @return array<string, mixed> status、runtime、backend、miss、write，以及可选的 groups。
	 */
	public static function meta( bool $withGroups = false ): array {
		$status = 'active';

		if ( static::$degraded ) {
			$status = 'degraded';
		} elseif ( static::getPersistentBackend() === null ) {
			$status = 'off';
		}

		$meta = array(
			'status'  => $status,
			'runtime' => static::$stats['runtime'],
			'backend' => static::$stats['backend'],
			'miss'    => static::$stats['miss'],
			'write'   => static::$stats['write'],
		);

		if ( $withGroups ) {
			ksort( static::$stats['groups'] );
			$meta['groups'] = static::$stats['groups'];
		}

		return $meta;
	}

	/**
	 * 累加一项对象缓存统计，并同步记到对应缓存组。
	 *
	 * @param string $group 缓存组名。
	 * @param string $kind 统计项：runtime / backend / miss / write。
	 * @param int    $count 累加次数。
	 * @return void 无返回值。
	 */
	private static function recordStat( string $group, string $kind, int $count = 1 ): void {
		static::$stats[ $kind ] += $count;

		if ( ! isset( static::$stats['groups'][ $group ] ) ) {
			static::$stats['groups'][ $group ] = array(
				'runtime' => 0,
				'backend' => 0,
				'miss'    => 0,
				'write'   => 0,
			);
		}

		static::$stats['groups'][ $group ][ $kind ] += $count;
	}

	/**
	 * 只写请求内缓存，不访问持久化后端：供 Invalidator 缓存表级代际使用。
	 *
	 * @param int|string $key   缓存键。
	 * @param string     $group 缓存组。
	 * @param mixed      $data  缓存值。
	 * @return void 无返回值。
	 */
	public static function setRuntime( int|string $key, string $group, mixed $data ): void {
		static::$runtime[ static::key( $key, $group ) ] = $data;
	}

	/**
	 * 只读请求内缓存，不访问持久化后端：$found 区分未命中与存了 false。
	 *
	 * @param int|string $key   缓存键。
	 * @param string     $group 缓存组。
	 * @param ?bool      $found 是否命中，由调用方按引用传入。
	 * @return mixed 缓存值；未命中返回 false。
	 */
	public static function getRuntime( int|string $key, string $group, ?bool &$found ): mixed {
		$name  = static::key( $key, $group );
		$found = array_key_exists( $name, static::$runtime );

		return $found ? static::$runtime[ $name ] : false;
	}

	/**
	 * 读取一个缓存值；$found 区分“存了 false”和“未命中”。
	 *
	 * $force 为 true 时跳过请求内缓存直读后端，并用结果刷新请求内缓存。
	 *
	 * @param int|string $key   缓存键。
	 * @param string     $group 缓存组。
	 * @param ?bool      $found 是否命中，由调用方按引用传入。
	 * @param bool       $force 是否绕过请求内缓存，默认 false。
	 * @return mixed 缓存值；未命中或后端不可用时返回 false。
	 */
	public static function get( int|string $key, string $group, ?bool &$found, bool $force = false ): mixed {
		$found = false;
		$name  = static::key( $key, $group );

		if ( ! $force && array_key_exists( $name, static::$runtime ) ) {
			$found = true;
			static::recordStat( $group, 'runtime' );
			return static::$runtime[ $name ];
		}

		$backend = static::getPersistentBackend();

		if ( $backend === null ) {
			static::recordStat( $group, 'miss' );
			return false;
		}

		try {
			$payload = $backend->get( $name );
		} catch ( CacheBackendException $e ) {
			static::$degraded = true;
			Logger::error( 'Object cache read failed: ' . $e->getMessage() );
			static::recordStat( $group, 'miss' );
			return false;
		}

		if ( ! is_string( $payload ) ) {
			static::recordStat( $group, 'miss' );
			return false;
		}

		$value                    = static::decode( $payload );
		static::$runtime[ $name ] = $value;
		$found                    = true;
		static::recordStat( $group, 'backend' );

		return $value;
	}

	/**
	 * 一次读取多个缓存值，缺失的键返回 false。
	 *
	 * @param array<int|string> $keys  缓存键列表。
	 * @param string            $group 缓存组。
	 * @return array<int|string, mixed> 键 => 值，缺失为 false。
	 */
	public static function getMultiple( array $keys, string $group ): array {
		$result = array();
		$misses = array();

		foreach ( $keys as $key ) {
			$name = static::key( $key, $group );

			if ( array_key_exists( $name, static::$runtime ) ) {
				$result[ $key ] = static::$runtime[ $name ];
				static::recordStat( $group, 'runtime' );
			} else {
				$result[ $key ]  = false;
				$misses[ $name ] = $key;
			}
		}

		if ( $misses === array() ) {
			return $result;
		}

		$backend = static::getPersistentBackend();
		$values  = array();

		if ( $backend !== null ) {
			try {
				$values = $backend->getMultiple( array_keys( $misses ) );
			} catch ( CacheBackendException $e ) {
				static::$degraded = true;
				Logger::error( 'Object cache batch read failed: ' . $e->getMessage() );
			}
		}

		foreach ( $misses as $name => $key ) {
			$payload = $values[ $name ] ?? false;

			if ( is_string( $payload ) ) {
				$value                    = static::decode( $payload );
				$result[ $key ]           = $value;
				static::$runtime[ $name ] = $value;
				static::recordStat( $group, 'backend' );
				continue;
			}

			static::recordStat( $group, 'miss' );
		}

		return $result;
	}

	/**
	 * 写入缓存；$condition 为 nx 时仅键不存在才写，为 xx 时仅键存在才写。
	 *
	 * @param int|string $key       缓存键。
	 * @param mixed      $data      缓存值。
	 * @param string     $group     缓存组。
	 * @param int        $expire    过期秒数；0 或负数表示取全局 cache.ttl（默认 300 秒）。
	 * @param ?string    $condition 写入条件：nx / xx / null。
	 * @return bool 是否写入成功。
	 */
	public static function set( int|string $key, mixed $data, string $group, int $expire, ?string $condition = null ): bool {
		if ( $expire <= 0 ) {
			$expire = CacheBackendFactory::defaultTtl();
		}
		$expire = static::getTtlWithJitter( $expire );

		$name      = static::key( $key, $group );
		$inRuntime = array_key_exists( $name, static::$runtime );

		// nx 若请求内已有值可直接判定；xx 无法据此判断后端是否已有该键，交给后端。
		if ( $condition === 'nx' && $inRuntime ) {
			return false;
		}

		$backend = static::getPersistentBackend();

		if ( $backend === null ) {
			if ( $condition === 'xx' && ! $inRuntime ) {
				return false;
			}

			static::$runtime[ $name ] = $data;
			static::recordStat( $group, 'write' );
			return true;
		}

		try {
			$result = $backend->set( $name, static::encode( $data ), $expire, $condition );
		} catch ( CacheBackendException $e ) {
			static::$degraded = true;
			Logger::error( 'Object cache write failed: ' . $e->getMessage() );
			static::$runtime[ $name ] = $data;
			static::recordStat( $group, 'write' );
			return true;
		}

		if ( $result ) {
			static::$runtime[ $name ] = $data;
			static::recordStat( $group, 'write' );
		}

		return $result;
	}

	/**
	 * 一次写入多个缓存值，返回每个键是否写入成功。
	 *
	 * @param array<int|string, mixed> $data      键 => 值。
	 * @param string                   $group     缓存组。
	 * @param int                      $expire    过期秒数；0 或负数表示取全局 cache.ttl（默认 300 秒）。
	 * @param ?string                  $condition 写入条件：nx / xx / null。
	 * @return array<int|string, bool> 键 => 是否写入成功。
	 */
	public static function setMultiple( array $data, string $group, int $expire, ?string $condition = null ): array {
		if ( $expire <= 0 ) {
			$expire = CacheBackendFactory::defaultTtl();
		}

		$result = array();

		if ( $condition !== null ) {
			foreach ( $data as $key => $value ) {
				$result[ $key ] = static::set( $key, $value, $group, $expire, $condition );
			}
			return $result;
		}

		$expire = static::getTtlWithJitter( $expire );
		$items  = array();
		$names = array();
		foreach ( $data as $key => $value ) {
			$name           = static::key( $key, $group );
			$names[ $key ]  = $name;
			$items[ $name ] = static::encode( $value );
			$result[ $key ] = true;
		}

		$backend = static::getPersistentBackend();
		if ( $backend !== null && $items !== array() ) {
			try {
				if ( ! $backend->setMultiple( $items, $expire ) ) {
					// pipeline 部分写入失败，无法确定哪些键已落盘：不回填请求内缓存，也不把整批标记为成功。
					return array_fill_keys( array_keys( $data ), false );
				}
			} catch ( CacheBackendException $e ) {
				static::$degraded = true;
				Logger::error( 'Object cache batch write failed: ' . $e->getMessage() );
			}
		}

		foreach ( $data as $key => $value ) {
			static::$runtime[ $names[ $key ] ] = $value;
		}

		static::recordStat( $group, 'write', count( $data ) );

		return $result;
	}

	/**
	 * 删除一个缓存键。
	 *
	 * @param int|string $key   缓存键。
	 * @param string     $group 缓存组。
	 * @return bool 是否删除了已存在的键。
	 */
	public static function delete( int|string $key, string $group ): bool {
		$name      = static::key( $key, $group );
		$inRuntime = array_key_exists( $name, static::$runtime );

		unset( static::$runtime[ $name ] );

		$backend = static::getPersistentBackend();

		if ( $backend === null ) {
			return $inRuntime;
		}

		try {
			$deleted = $backend->delete( $name );
			return $deleted || $inRuntime;
		} catch ( CacheBackendException $e ) {
			static::$degraded = true;
			Logger::error( 'Object cache delete failed: ' . $e->getMessage() );
			return $inRuntime;
		}
	}

	/**
	 * 一次删除多个缓存键。
	 *
	 * @param array<int|string> $keys  缓存键列表。
	 * @param string            $group 缓存组。
	 * @return array<int|string, bool> 键 => 是否删除了已存在的键。
	 */
	public static function deleteMultiple( array $keys, string $group ): array {
		$result = array();

		foreach ( $keys as $key ) {
			$result[ $key ] = static::delete( $key, $group );
		}

		return $result;
	}

	/**
	 * 增减整数缓存值；键不存在或原值不是整数时返回 false。持久层关闭时只增减请求内值。
	 *
	 * @param int|string $key       缓存键。
	 * @param string     $group     缓存组。
	 * @param int        $offset    增减量；负数表示反向变化。
	 * @param bool       $decrement true 为递减，false 为递增。
	 * @return int|false 变化后的值，失败返回 false。
	 */
	public static function change( int|string $key, string $group, int $offset, bool $decrement ): int|false {
		$name      = static::key( $key, $group );
		$inRuntime = array_key_exists( $name, static::$runtime );

		$backend = static::getPersistentBackend();

		if ( $backend === null ) {
			if ( ! $inRuntime || ! is_int( static::$runtime[ $name ] ) ) {
				return false;
			}

			$value                    = static::$runtime[ $name ] + ( $decrement ? -$offset : $offset );
			static::$runtime[ $name ] = $value;

			return $value;
		}

		// 请求内已有值时用它的类型判断，省掉一次 GET；结果仍写回后端，避免计数丢失。
		if ( $inRuntime ) {
			$value = static::$runtime[ $name ];

			if ( ! is_int( $value ) ) {
				return false;
			}
		} else {
			try {
				$payload = $backend->get( $name );
			} catch ( CacheBackendException $e ) {
				static::$degraded = true;
				Logger::error( 'Object cache counter read failed: ' . $e->getMessage() );
				return false;
			}

			if ( ! is_string( $payload ) ) {
				return false;
			}

			if ( preg_match( '/^-?\d+$/', $payload ) !== 1 ) {
				return false;
			}
		}

		try {
			$result = $backend->change( $name, $offset, $decrement );
		} catch ( CacheBackendException $e ) {
			static::$degraded = true;
			Logger::error( 'Object cache counter write failed: ' . $e->getMessage() );
			return false;
		}

		if ( $result !== false ) {
			static::$runtime[ $name ] = $result;
		}

		return $result;
	}

	/**
	 * 清空全部对象缓存键，不影响查询缓存与代际键。
	 *
	 * @return bool 是否删除完成。
	 */
	public static function flush(): bool {
		static::$runtime = array();
		$backend         = static::getPersistentBackend();

		if ( $backend === null ) {
			return false;
		}

		try {
			return $backend->flushByPrefix( CacheBackendFactory::prefix() . 'obj:' );
		} catch ( CacheBackendException $e ) {
			static::$degraded = true;
			Logger::error( 'Object cache flush failed: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * 只清空指定组的缓存键。
	 *
	 * @param string $group 缓存组。
	 * @return bool 是否删除完成。
	 */
	public static function flushGroup( string $group ): bool {
		static::flushRuntimeGroup( $group );

		$prefix  = CacheBackendFactory::prefix() . 'obj:' . rawurlencode( $group ) . ':';
		$backend = static::getPersistentBackend();

		if ( $backend === null ) {
			return false;
		}

		try {
			return $backend->flushByPrefix( $prefix );
		} catch ( CacheBackendException $e ) {
			static::$degraded = true;
			Logger::error( 'Object cache group flush failed: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * 只清空指定组的请求内缓存，不触碰持久化后端。
	 *
	 * 表级代际递增时同步清掉请求内 L1；后端正文靠代际变化自然失效，
	 * 无需扫描删除。
	 *
	 * @param string $group 缓存组。
	 * @return void 无返回值。
	 */
	public static function flushRuntimeGroup( string $group ): void {
		$prefix = CacheBackendFactory::prefix() . 'obj:' . rawurlencode( $group ) . ':';

		foreach ( array_keys( static::$runtime ) as $name ) {
			if ( str_starts_with( $name, $prefix ) ) {
				unset( static::$runtime[ $name ] );
			}
		}
	}

	/**
	 * 取得当前可用的持久化后端；后端未启用、默认 ttl 非正或本请求已降级时按关闭处理。
	 * 供 Invalidator 等共用同一套持久层开关，避免各处自行判断 ttl 与后端。
	 *
	 * @return ?CacheBackend 可用后端，或 null。
	 */
	public static function getPersistentBackend(): ?CacheBackend {
		if ( static::$degraded || CacheBackendFactory::defaultTtl() <= 0 ) {
			return null;
		}

		return CacheBackendFactory::current();
	}

	/**
	 * 基础 TTL 加 ±10% 随机抖动；供所有缓存写入统一调用，避免同批键同时过期。
	 *
	 * @param int $base 基础秒数；非正数原样返回。
	 * @return int 抖动后的秒数，最小为 1。
	 */
	public static function getTtlWithJitter( int $base ): int {
		if ( $base <= 0 ) {
			return $base;
		}

		$delta = random_int( -static::JITTER_PERCENT, static::JITTER_PERCENT );

		return max( 1, $base + (int) round( $base * $delta / 100 ) );
	}

	/**
	 * 拼出带域名前缀隔离的完整缓存键名。
	 *
	 * @param int|string $key   缓存键。
	 * @param string     $group 缓存组。
	 * @return string 完整缓存键名。
	 */
	private static function key( int|string $key, string $group ): string {
		return CacheBackendFactory::prefix() . 'obj:' . rawurlencode( $group ) . ':' . rawurlencode( (string) $key );
	}

	/**
	 * 编码缓存值：整数裸存，其余用 s: 前缀加 serialize。
	 *
	 * @param mixed $data 缓存值。
	 * @return string 编码后的值。
	 */
	private static function encode( mixed $data ): string {
		return is_int( $data ) ? (string) $data : 's:' . serialize( $data );
	}

	/**
	 * 解码缓存值；格式异常时按未命中处理。
	 *
	 * @param string $payload 后端返回的原始值。
	 * @return mixed 解码后的值。
	 */
	private static function decode( string $payload ): mixed {
		if ( preg_match( '/^-?\d+$/', $payload ) === 1 ) {
			return (int) $payload;
		}

		if ( ! str_starts_with( $payload, 's:' ) ) {
			return false;
		}

		return unserialize( substr( $payload, 2 ) );
	}
}
