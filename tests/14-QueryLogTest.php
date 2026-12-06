<?php
declare( strict_types=1 );

use App\DB\LoggedMedoo;

/**
 * 验证 Medoo 自带的查询耗时日志能按条输出：开启 logging 后每条 SQL 都有 duration，
 * 请求开头 resetLog() 清空后不残留上一轮数据。
 */
test( 'LoggedMedoo：loggedQueries 返回每条 SQL 的执行耗时', static function (): void {
	$medoo = new LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'logging'  => true,
		)
	);
	$medoo->exec( 'CREATE TABLE test_log ( id INTEGER PRIMARY KEY, name TEXT )' );
	$medoo->insert( 'test_log', array( 'name' => 'Alice' ) );

	$queries = $medoo->loggedQueries();

	assertSame( 2, count( $queries ) );
	assertSame( 2, $medoo->queryCount() );
	assertSame( 'CREATE TABLE test_log ( id INTEGER PRIMARY KEY, name TEXT )', $queries[0]['sql'] );
	assertTrue( str_contains( $queries[1]['sql'], 'Alice' ) );
	assertTrue( is_float( $queries[0]['duration'] ) );
	assertTrue( $queries[0]['duration'] >= 0.0 );
	assertTrue( is_float( $queries[1]['duration'] ) );
	assertTrue( $queries[1]['duration'] >= 0.0 );

	$medoo->resetLog();

	assertSame( array(), $medoo->loggedQueries() );
	assertSame( 0, $medoo->queryCount() );
} );
