<?php
declare( strict_types=1 );

/**
 * 假 Redis 加载器：只在 phpredis 扩展缺失时引入实现。
 * 实现必须放在另一个文件里，否则 PHP 会在编译期提前绑定类声明，
 * 让本文件的 class_exists() 误判为「扩展已加载」。
 */
if ( class_exists( 'Redis' ) ) {
	define( 'FAKE_REDIS', false );
	return;
}

if ( ! class_exists( 'RedisException' ) ) {
	class RedisException extends Exception {}
}

require_once __DIR__ . '/FakeRedisClass.php';

define( 'FAKE_REDIS', true );
