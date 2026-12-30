<?php
declare( strict_types=1 );

namespace App\Cache\Backend;

/**
 * 持久化缓存后端契约。
 *
 * ObjectCache、QueryCache、Invalidator、RateLimiter 与健康探测共用本接口：
 * 传入完整缓存键与编码后的字符串，后端负责管理连接，并把读写异常转换为 CacheBackendException。
 * 后端不可用或读写失败时，各调用方按自身语义降级：
 * ObjectCache 退化为请求内缓存，查询缓存直查库，限流放行，失效入口只记日志。
 * 日志由调用方按场景记录，后端实现只负责转换异常并清理自己的连接。
 */
interface CacheBackend {
	/**
	 * 读取一个原始值；未命中返回 false。
	 *
	 * @param string $name 完整缓存键。
	 * @return string|false 原始值；未命中为 false。
	 */
	public function get( string $name ): string|false;

	/**
	 * 一次读取多个原始值；未命中的键返回 false。
	 *
	 * @param array<int, string> $names 完整缓存键列表。
	 * @return array<string, string|false> 完整缓存键 => 原始值或 false。
	 */
	public function getMultiple( array $names ): array;

	/**
	 * 写入一个原始值；condition 为 nx / xx 时按后端语义判断能否写入。
	 *
	 * @param string  $name      完整缓存键。
	 * @param string  $payload   编码后的值。
	 * @param int     $expire    过期秒数；0 表示永不过期。
	 * @param ?string $condition 写入条件：nx / xx / null。
	 * @return bool 是否写入成功。
	 */
	public function set( string $name, string $payload, int $expire, ?string $condition ): bool;

	/**
	 * 一次写入多个原始值；不设写入条件，过期秒数对所有键一致。
	 *
	 * @param array<string, string> $items  完整缓存键 => 编码后的值。
	 * @param int                   $expire 过期秒数；0 表示永不过期。
	 * @return bool 是否写入成功。
	 */
	public function setMultiple( array $items, int $expire ): bool;

	/**
	 * 删除一个缓存键。
	 *
	 * @param string $name 完整缓存键。
	 * @return bool 是否删除了已存在的键。
	 */
	public function delete( string $name ): bool;

	/**
	 * 增减整数值；decrement 为 true 时减去 offset，否则加上 offset。
	 *
	 * @param string $name      完整缓存键。
	 * @param int    $offset    增减量。
	 * @param bool   $decrement 是否递减。
	 * @return int|false 变化后的值；键不存在或原值非整数时返回 false。
	 */
	public function change( string $name, int $offset, bool $decrement ): int|false;

	/**
	 * 设置已有键的过期时间；键不存在时返回 false。
	 *
	 * @param string $name 完整缓存键。
	 * @param int    $ttl  过期秒数。
	 * @return bool 是否设置成功。
	 */
	public function expire( string $name, int $ttl ): bool;

	/**
	 * 删除前缀匹配的全部键。
	 *
	 * @param string $prefix 键前缀。
	 * @return bool 是否完成删除。
	 */
	public function flushByPrefix( string $prefix ): bool;

	/**
	 * 探测后端是否可用。
	 *
	 * @return bool 可用返回 true。
	 */
	public function ping(): bool;
}
