<?php
declare( strict_types=1 );

use App\Cache\RedisConnection;
use App\Config;

test( '不同域名绑定不同库时库标识与缓存前缀同时隔离', function (): void {
	$a = cacheFixture( 'db_a' );
	$b = cacheFixture( 'db_b' );

	assertNotSame( $a->dbIdentity(), $b->dbIdentity(), '不同数据库应有不同库标识' );
	assertNotSame( $a->cachePrefix, $b->cachePrefix, '不同数据库应有不同缓存前缀' );

	RedisConnection::configure( $a );
	$identity = RedisConnection::identity();
	RedisConnection::configure( $b );

	assertSame( $identity, RedisConnection::identity(), '同一 Redis 实例应共用连接标识' );
} );

test( '同一数据库仅切换表前缀也会隔离缓存', function (): void {
	$a = cacheFixture( 'db_a', 'wp_' );
	$b = cacheFixture( 'db_a', 'wpb_' );

	assertNotSame( $a->dbIdentity(), $b->dbIdentity(), '表前缀参与库标识' );
	assertNotSame( $a->cachePrefix, $b->cachePrefix, '表前缀参与缓存前缀' );

	RedisConnection::configure( $a );
	$identity = RedisConnection::identity();
	RedisConnection::configure( $b );

	assertSame( $identity, RedisConnection::identity(), '表前缀不影响 Redis 连接标识' );
} );

test( 'Redis 默认参数内置，连接参数钩子可读取配置并覆盖', function (): void {
	$config   = cacheFixture( 'db_a' );
	$captured = array();
	$override = static function ( array $params, Config $current ) use ( &$captured ): array {
		$captured       = array( $params, $current->dbName );
		$params['port'] = 6381;

		return $params;
	};

	RedisConnection::configure( $config );
	$default    = RedisConnection::identity();
	$overridden = null;

	add_filter( 'wpapi_redis_connection_params', $override, 10, 2 );

	try {
		RedisConnection::configure( $config );
		$overridden = RedisConnection::identity();
	} finally {
		remove_filter( 'wpapi_redis_connection_params', $override, 10 );
		RedisConnection::configure( $config );
	}

	assertSame(
		array( 'host' => '127.0.0.1', 'port' => 6379, 'password' => '', 'database' => 0 ),
		$captured[0],
		'默认连接参数由 Redis 类提供'
	);
	assertSame( 'db_a', $captured[1], '钩子第二参数为当前配置' );
	assertNotSame( $default, $overridden, '参数改写后应换用新连接标识' );
} );

test( '连接参数钩子返回非数组时沿用默认值', function (): void {
	$config   = cacheFixture( 'db_a' );
	$override = static fn (): string => 'invalid';

	RedisConnection::configure( $config );
	$default = RedisConnection::identity();

	add_filter( 'wpapi_redis_connection_params', $override );

	try {
		RedisConnection::configure( $config );
		assertSame( $default, RedisConnection::identity() );
	} finally {
		remove_filter( 'wpapi_redis_connection_params', $override );
		RedisConnection::configure( $config );
	}
} );

test( '纯 API 站点配置默认关闭且可开启', function (): void {
	$values = fixtureConfig();
	assertFalse( Config::fromArray( $values )->apiOnly );

	$values['app']['api_only'] = true;
	assertTrue( Config::fromArray( $values )->apiOnly );
} );

test( '数据库必填项为空时拒绝启动', function (): void {
	$values = fixtureConfig();
	$values['db']['database'] = '';

	assertThrows( InvalidArgumentException::class, static fn () => Config::fromArray( $values ) );
} );
