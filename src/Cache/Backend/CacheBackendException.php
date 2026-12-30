<?php
declare( strict_types=1 );

namespace App\Cache\Backend;

use RuntimeException;

/**
 * 持久化缓存后端不可用或读写失败。
 *
 * 后端实现只清理自己的连接并抛出本异常，具体降级方式与日志由各调用方按场景处理。
 */
final class CacheBackendException extends RuntimeException {}
