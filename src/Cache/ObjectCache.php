<?php
declare( strict_types=1 );

namespace App\Cache;

use App\Logging\Logger;

/**
 * WordPress object cache 兼容层，持久部分委托给可替换的缓存后端。
 *
 * 由 src/Function/cache.php 的全局 wp_cache_* 函数调用，让不加载 WordPress 核心的
 * 旧代码也能复用对象缓存 API。持久化读写经 CacheBackend 接口，默认由 RedisBackend
 * 实现、CacheBackendFactory 选择；后端不可用时退化为只读写请求内缓存，不抛异常。
 *
 * 请求内缓存：$runtime 以完整缓存键名为键、解码后的值为值，命中不再访问后端；
 * set / delete 同步更新它，保证同一请求内立即可见。Application::handle() 每请求调用
 * resetRuntime() 清空，worker 下不跨请求残留；Row 写库成功后也调用它，避免
 * PostDataLoader 等批量预取留下的 runtime 值在同请求后续读取中变旧。$force 为 true
 * 时绕过它直读后端。setRuntime() / getRuntime() 只访问这份请求内数组，供批量预取使用，
 * 不碰持久化层。
 *
 * 键格式：前缀 + obj: + group + : + key，group / key 均做 rawurlencode，避免分隔符冲突。
 * 值格式：整数直接存十进制字符串，其余存 s:serialize(任意值)；整数裸存便于后端
 * 直接增减，同时不会与始终带 s: 前缀的序列化值混淆。
 */
final class ObjectCache {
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
	 * 清空请求内缓存；持久化后端不受影响。
	 *
	 * 每请求开头由 Application 调用，Row 写库成功后也调用，以清掉批量预取的旧值。
	 * @return void 无返回值，清空请求级缓存
	 */
	public static function resetRuntime(): void {
		static::$runtime = array();
	}

	/**
	 * 只写请求内缓存，不访问持久化后端：供批量预取把结果留在当前请求。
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
			return static::$runtime[ $name ];
		}

		$backend = CacheBackendFactory::current();

		if ( $backend === null ) {
			return false;
		}

		try {
			$payload = $backend->get( $name );
		} catch ( CacheBackendException $e ) {
			Logger::error( '对象缓存读取失败：' . $e->getMessage() );
			return false;
		}

		if ( ! is_string( $payload ) ) {
			return false;
		}

		$value                    = static::decode( $payload );
		static::$runtime[ $name ] = $value;
		$found                    = true;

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
			} else {
				$result[ $key ]  = false;
				$misses[ $name ] = $key;
			}
		}

		if ( $misses === array() ) {
			return $result;
		}

		$backend = CacheBackendFactory::current();

		if ( $backend === null ) {
			return $result;
		}

		try {
			$values = $backend->getMultiple( array_keys( $misses ) );
		} catch ( CacheBackendException $e ) {
			Logger::error( '对象缓存批量读取失败：' . $e->getMessage() );
			return $result;
		}

		foreach ( $misses as $name => $key ) {
			$payload = $values[ $name ] ?? false;

			if ( is_string( $payload ) ) {
				$value                    = static::decode( $payload );
				$result[ $key ]           = $value;
				static::$runtime[ $name ] = $value;
			}
		}

		return $result;
	}

	/**
	 * 写入缓存；$condition 为 nx 时仅键不存在才写，为 xx 时仅键存在才写。
	 *
	 * @param int|string $key       缓存键。
	 * @param mixed      $data      缓存值。
	 * @param string     $group     缓存组。
	 * @param int        $expire    过期秒数；0 表示永不过期。
	 * @param ?string    $condition 写入条件：nx / xx / null。
	 * @return bool 是否写入成功。
	 */
	public static function set( int|string $key, mixed $data, string $group, int $expire, ?string $condition = null ): bool {
		$name      = static::key( $key, $group );
		$inRuntime = array_key_exists( $name, static::$runtime );

		// nx 若请求内已有值可直接判定；xx 无法据此判断后端是否已有该键，交给后端。
		if ( $condition === 'nx' && $inRuntime ) {
			return false;
		}

		$backend = CacheBackendFactory::current();

		if ( $backend === null ) {
			if ( $condition === 'xx' && ! $inRuntime ) {
				return false;
			}

			static::$runtime[ $name ] = $data;
			return true;
		}

		try {
			$result = $backend->set( $name, static::encode( $data ), $expire, $condition );
		} catch ( CacheBackendException $e ) {
			Logger::error( '对象缓存写入失败：' . $e->getMessage() );
			static::$runtime[ $name ] = $data;
			return true;
		}

		if ( $result ) {
			static::$runtime[ $name ] = $data;
		}

		return $result;
	}

	/**
	 * 一次写入多个缓存值，返回每个键是否写入成功。
	 *
	 * @param array<int|string, mixed> $data      键 => 值。
	 * @param string                   $group     缓存组。
	 * @param int                      $expire    过期秒数；0 表示永不过期。
	 * @param ?string                  $condition 写入条件：nx / xx / null。
	 * @return array<int|string, bool> 键 => 是否写入成功。
	 */
	public static function setMultiple( array $data, string $group, int $expire, ?string $condition = null ): array {
		$result = array();

		foreach ( $data as $key => $value ) {
			$result[ $key ] = static::set( $key, $value, $group, $expire, $condition );
		}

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

		$backend = CacheBackendFactory::current();

		if ( $backend === null ) {
			return $inRuntime;
		}

		try {
			$deleted = $backend->delete( $name );
			return $deleted || $inRuntime;
		} catch ( CacheBackendException $e ) {
			Logger::error( '对象缓存删除失败：' . $e->getMessage() );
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
	 * 增减整数缓存值；键不存在或原值不是整数时返回 false。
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

		$backend = CacheBackendFactory::current();

		if ( $backend === null ) {
			return false;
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
				Logger::error( '对象缓存计数读取失败：' . $e->getMessage() );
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
			Logger::error( '对象缓存计数写入失败：' . $e->getMessage() );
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
		$backend         = CacheBackendFactory::current();

		if ( $backend === null ) {
			return false;
		}

		try {
			return $backend->flushByPrefix( CacheBackendFactory::prefix() . 'obj:' );
		} catch ( CacheBackendException $e ) {
			Logger::error( '对象缓存清空失败：' . $e->getMessage() );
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
		$prefix = CacheBackendFactory::prefix() . 'obj:' . rawurlencode( $group ) . ':';

		foreach ( array_keys( static::$runtime ) as $name ) {
			if ( str_starts_with( $name, $prefix ) ) {
				unset( static::$runtime[ $name ] );
			}
		}

		$backend = CacheBackendFactory::current();

		if ( $backend === null ) {
			return false;
		}

		try {
			return $backend->flushByPrefix( $prefix );
		} catch ( CacheBackendException $e ) {
			Logger::error( '对象缓存分组清空失败：' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * 拼出隔离的缓存键名。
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
