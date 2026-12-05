<?php
declare( strict_types=1 );

/**
 * WordPress 序列化函数兼容层。
 *
 * 对照 wp-includes/functions.php 的函数名与语义，供 meta / option 数据访问类做
 * 值的序列化往返：数组与对象写入前 serialize，读出时若是序列化串则还原，标量
 * 原样存取。仅在独立服务中使用：与 WordPress 核心同时加载会产生同名函数冲突。
 */

/**
 * 判断值是否形如 PHP 序列化串。
 *
 * 识别按 WP 的宽松规则：只校验类型前缀与结尾字符，不做完整语法分析。误判时
 * unserialize 会失败，调用方原样返回原始值，不会破坏数据。
 *
 * @param mixed $data 待判断的值。
 * @return bool 形如序列化串时为 true；非字符串、长度不足或前缀不识别为 false。
 */
function is_serialized( mixed $data ): bool {
	if ( ! is_string( $data ) ) {
		return false;
	}

	$length = strlen( $data );
	if ( $length < 4 ) {
		return false;
	}

	$last = $data[ $length - 1 ];

	switch ( $data[0] ) {
		case 'a':
		case 'O':
			return (bool) preg_match( '/\A[aO]:\d+:/s', $data );

		case 'b':
		case 'i':
		case 'd':
			return in_array( $last, array( ';', '}' ), true )
				&& (bool) preg_match( '/\A[bid]:[-+0-9.E]+;\z/s', $data );

		case 's':
			return $last === ';' && (bool) preg_match( '/\As:\d+:"/s', $data );

		case 'N':
			return $data === 'N;';
	}

	return false;
}

/**
 * 需要时序列化：数组与对象转序列化串，其余原样返回。
 *
 * @param mixed $data 待写入的值。
 * @return mixed 标量原样返回；数组与对象返回序列化串。长得像序列化串的标量会
 *               再包一层，避免读取时被误还原（WP 同款防双重语义）。
 */
function maybe_serialize( mixed $data ): mixed {
	if ( is_array( $data ) || is_object( $data ) ) {
		return serialize( $data );
	}

	if ( is_serialized( $data ) ) {
		return serialize( $data );
	}

	return $data;
}

/**
 * 需要时还原：序列化串反序列化，其余原样返回。
 *
 * @param mixed $data 读出的原始值。
 * @return mixed 还原后的值；还原失败时原样返回原始字符串，不抛异常。允许
 *               allowed_classes 为 false，对象会还原成不完整类，与 WP 6.x
 *               及项目内其他 unserialize 调用一致。
 */
function maybe_unserialize( mixed $data ): mixed {
	if ( ! is_serialized( $data ) ) {
		return $data;
	}

	// b:0; 是合法的序列化值 false，与还原失败无法区分，单独处理。
	if ( $data === 'b:0;' ) {
		return false;
	}

	$value = @unserialize( $data, array( 'allowed_classes' => false ) );

	return $value === false ? $data : $value;
}
