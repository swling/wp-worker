<?php
declare( strict_types=1 );

test( 'is_serialized 按 WordPress 宽松规则识别序列化串', function (): void {
	assertTrue( is_serialized( 'a:1:{i:0;s:1:"x";}' ) );
	assertTrue( is_serialized( 'b:0;' ) );
	assertFalse( is_serialized( 'N;' ) );
	assertTrue( is_serialized( 's:5:"hello";' ) );
	assertFalse( is_serialized( 'plain' ) );
	assertFalse( is_serialized( 123 ) );
	assertFalse( is_serialized( array( 1 ) ) );
	assertFalse( is_serialized( 'a:x:{}' ) );
} );

test( '数组与对象写入前序列化，标量原样写入', function (): void {
	$value = array( 'nickname' => '小明', 'nested' => array( 1, 2 ) );

	assertSame( serialize( $value ), maybe_serialize( $value ) );
	assertSame( 'plain', maybe_serialize( 'plain' ) );
	assertSame( 42, maybe_serialize( 42 ) );
	assertSame( serialize( new stdClass() ), maybe_serialize( new stdClass() ) );
} );

test( '形似序列化串的标量会再包一层，往返后仍是原字符串', function (): void {
	foreach ( array( 'b:0;', 'i:15;', 'a:1:{i:0;s:1:"x";}' ) as $value ) {
		$stored = maybe_serialize( $value );

		assertSame( serialize( $value ), $stored );
		assertSame( $value, maybe_unserialize( $stored ) );
	}
} );

test( '合法序列化值正常还原，b:0; 还原为 false', function (): void {
	$value = array( 'a' => 1, 'b' => array( 2, 3 ) );

	assertSame( $value, maybe_unserialize( maybe_serialize( $value ) ) );
	assertSame( false, maybe_unserialize( 'b:0;' ) );
	assertSame( 15, maybe_unserialize( 'i:15;' ) );
	assertSame( 'N;', maybe_unserialize( 'N;' ), 'N; 长度不足，按 WP 规则不识别，原样返回' );
} );

test( '还原失败时原样返回，对象不允许自动实例化', function (): void {
	$broken = 'a:999:{i:0;s:1:"x";}';

	assertSame( $broken, maybe_unserialize( $broken ) );
	assertSame( 'plain', maybe_unserialize( 'plain' ) );

	$object = maybe_unserialize( serialize( new stdClass() ) );

	assertTrue( is_object( $object ) );
	assertSame( '__PHP_Incomplete_Class', get_class( $object ) );
} );
