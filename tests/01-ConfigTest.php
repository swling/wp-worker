<?php
declare( strict_types=1 );

use App\Config;

test( '不同域名绑定不同库时库标识与缓存前缀同时隔离', function (): void {
	$a = cacheFixture( 'db_a' );
	$b = cacheFixture( 'db_b' );

	assertNotSame( $a->dbIdentity(), $b->dbIdentity(), '不同数据库应有不同库标识' );
	assertNotSame( $a->redisPrefix, $b->redisPrefix, '不同数据库应有不同缓存前缀' );
	assertSame( $a->redisIdentity(), $b->redisIdentity(), '同一 Redis 实例应共用连接标识' );
} );

test( '同一数据库仅切换表前缀也会隔离缓存', function (): void {
	$a = cacheFixture( 'db_a', 'wp_' );
	$b = cacheFixture( 'db_a', 'wpb_' );

	assertNotSame( $a->dbIdentity(), $b->dbIdentity(), '表前缀参与库标识' );
	assertNotSame( $a->redisPrefix, $b->redisPrefix, '表前缀参与缓存前缀' );
	assertSame( $a->redisIdentity(), $b->redisIdentity(), '表前缀不影响 Redis 连接标识' );
} );

test( 'Redis 连接参数变化产生新的连接标识', function (): void {
	$values = fixtureConfig();
	$a      = Config::fromArray( $values );
	$values['redis']['database'] = 1;
	$b = Config::fromArray( $values );

	assertNotSame( $a->redisIdentity(), $b->redisIdentity(), '库编号不同应重连' );
	assertSame( $a->dbIdentity(), $b->dbIdentity(), 'Redis 配置不影响库标识' );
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
