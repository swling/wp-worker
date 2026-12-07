<?php
declare( strict_types=1 );

namespace App\Cache;

use RuntimeException;

/**
 * 持久化缓存后端不可用或读写失败。
 *
 * 后端实现只清理自己的连接并抛出本异常，日志由调用方按场景记录；
 * 各调用方按自身语义降级：ObjectCache 退化为请求内缓存，查询缓存直查库，
 * 限流放行，失效入口只记日志。
 */
final class CacheBackendException extends RuntimeException {}
