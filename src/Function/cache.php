<?php
declare( strict_types=1 );

use App\Cache\ObjectCache;

/**
 * WordPress object cache 函数兼容层。
 *
 * 对照 wp-includes/cache.php 的函数名与签名，把 wp_cache_* 映射到本项目的对象缓存实现，
 * 供不加载 WordPress 核心的旧代码直接调用。仅在独立服务中使用：与 WordPress 核心
 * 同时加载会产生同名函数冲突。
 *
 * ObjectCache 自带请求内缓存，持久化层未启用时仍可在同请求内复用；$force 用于跳过它直读后端。
 */

/**
 * 初始化对象缓存；本项目连接懒加载，无需预先建立。
 */
function wp_cache_init(): void {}

/**
 * 仅当键不存在时写入。
 *
 * @param int|string $key    缓存键。
 * @param mixed      $data   缓存值。
 * @param string     $group  缓存组。
 * @param int        $expire 过期秒数，0 或负数表示取全局 cache.ttl。
 * @return bool 是否写入成功。
 */
function wp_cache_add( int|string $key, mixed $data, string $group = '', int $expire = 0 ): bool {
	return ObjectCache::set( $key, $data, $group, $expire, 'nx' );
}

/**
 * 一次写入多个尚不存在的键。
 *
 * @param array<int|string, mixed> $data   键 => 值。
 * @param string                   $group  缓存组。
 * @param int                      $expire 过期秒数，0 或负数表示取全局 cache.ttl。
 * @return array<int|string, bool> 键 => 是否写入成功。
 */
function wp_cache_add_multiple( array $data, string $group = '', int $expire = 0 ): array {
	return ObjectCache::setMultiple( $data, $group, $expire, 'nx' );
}

/**
 * 仅当键已存在时替换其值。
 *
 * @param int|string $key    缓存键。
 * @param mixed      $data   新值。
 * @param string     $group  缓存组。
 * @param int        $expire 过期秒数，0 或负数表示取全局 cache.ttl。
 * @return bool 是否替换成功。
 */
function wp_cache_replace( int|string $key, mixed $data, string $group = '', int $expire = 0 ): bool {
	return ObjectCache::set( $key, $data, $group, $expire, 'xx' );
}

/**
 * 无条件写入缓存值。
 *
 * @param int|string $key    缓存键。
 * @param mixed      $data   缓存值。
 * @param string     $group  缓存组。
 * @param int        $expire 过期秒数，0 或负数表示取全局 cache.ttl。
 * @return bool 是否写入成功。
 */
function wp_cache_set( int|string $key, mixed $data, string $group = '', int $expire = 0 ): bool {
	return ObjectCache::set( $key, $data, $group, $expire );
}

/**
 * 一次写入多个键值。
 *
 * @param array<int|string, mixed> $data   键 => 值。
 * @param string                   $group  缓存组。
 * @param int                      $expire 过期秒数，0 或负数表示取全局 cache.ttl。
 * @return array<int|string, bool> 键 => 是否写入成功。
 */
function wp_cache_set_multiple( array $data, string $group = '', int $expire = 0 ): array {
	return ObjectCache::setMultiple( $data, $group, $expire );
}

/**
 * 按键和组读取缓存值。
 *
 * @param int|string $key   缓存键。
 * @param string     $group 缓存组。
 * @param bool       $force 为 true 时跳过请求内缓存，直读持久化后端。
 * @param ?bool      $found 是否命中，按引用返回。
 * @return mixed 缓存值；未命中返回 false。
 */
function wp_cache_get( int|string $key, string $group = '', bool $force = false, ?bool &$found = null ): mixed {
	return ObjectCache::get( $key, $group, $found, $force );
}

/**
 * 一次读取多个键。
 *
 * @param array<int|string> $keys  缓存键列表。
 * @param string            $group 缓存组。
 * @param bool              $force 保留参数，本层批量读不绕过请求内缓存。
 * @return array<int|string, mixed> 键 => 值，缺失为 false。
 */
function wp_cache_get_multiple( array $keys, string $group = '', bool $force = false ): array {
	return ObjectCache::getMultiple( $keys, $group );
}

/**
 * 删除一个缓存键。
 *
 * @param int|string $key   缓存键。
 * @param string     $group 缓存组。
 * @return bool 是否删除了已存在的键。
 */
function wp_cache_delete( int|string $key, string $group = '' ): bool {
	return ObjectCache::delete( $key, $group );
}

/**
 * 一次删除多个键。
 *
 * @param array<int|string> $keys  缓存键列表。
 * @param string            $group 缓存组。
 * @return array<int|string, bool> 键 => 是否删除了已存在的键。
 */
function wp_cache_delete_multiple( array $keys, string $group = '' ): array {
	return ObjectCache::deleteMultiple( $keys, $group );
}

/**
 * 递增整数缓存值；键不存在或原值不是整数时返回 false。
 *
 * @param int|string $key    缓存键。
 * @param int        $offset 递增步长。
 * @param string     $group  缓存组。
 * @return int|false 递增后的值。
 */
function wp_cache_incr( int|string $key, int $offset = 1, string $group = '' ): int|false {
	return ObjectCache::change( $key, $group, $offset, false );
}

/**
 * 递减整数缓存值；键不存在或原值不是整数时返回 false。
 *
 * @param int|string $key    缓存键。
 * @param int        $offset 递减步长。
 * @param string     $group  缓存组。
 * @return int|false 递减后的值。
 */
function wp_cache_decr( int|string $key, int $offset = 1, string $group = '' ): int|false {
	return ObjectCache::change( $key, $group, $offset, true );
}

/**
 * 清空全部对象缓存键，不影响查询缓存与代际键。
 *
 * @return bool 是否完成。
 */
function wp_cache_flush(): bool {
	return ObjectCache::flush();
}

/**
 * 清空请求内缓存，不影响持久化后端中的值。
 *
 * @return bool 恒为 true。
 */
function wp_cache_flush_runtime(): bool {
	ObjectCache::resetRuntime();

	return true;
}

/**
 * 清空指定组的缓存键。
 *
 * @param string $group 缓存组。
 * @return bool 是否完成。
 */
function wp_cache_flush_group( string $group ): bool {
	return ObjectCache::flushGroup( $group );
}

/**
 * 报告本层支持的特性。
 *
 * @param string $feature 特性名。
 * @return bool 是否支持。
 */
function wp_cache_supports( string $feature ): bool {
	return in_array(
		$feature,
		array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group' ),
		true
	);
}

/**
 * 关闭缓存：连接由后端实现持有，无需额外处理。
 *
 * @return bool 恒为 true。
 */
function wp_cache_close(): bool {
	return true;
}

/**
 * 把组标记为全局组；缓存键已按域名前缀隔离，本层无需区分。
 *
 * @param string|string[] $groups 组名或组名数组。
 */
function wp_cache_add_global_groups( string|array $groups ): void {}

/**
 * 把组标记为非持久组；本层不区分持久组与非持久组，未启用持久化后端时只用请求内缓存兜底。
 *
 * @param string|string[] $groups 组名或组名数组。
 */
function wp_cache_add_non_persistent_groups( string|array $groups ): void {}

/**
 * 切换站点；本服务不加载多站点逻辑，键不含 blog id。
 *
 * @param int $blog_id 站点 ID。
 */
function wp_cache_switch_to_blog( int $blog_id ): void {}

/**
 * 重置缓存键结构；WordPress 3.5 起已废弃，本层无需处理。
 *
 * @deprecated 3.5.0 使用 wp_cache_switch_to_blog()。
 */
function wp_cache_reset(): void {}
