<?php
declare( strict_types=1 );

use App\DB\Loader\MetaDataLoader;
use App\DB\Table\CommentMeta;
use App\DB\Table\PostMeta;
use App\DB\Table\TermMeta;
use App\DB\Table\UserMeta;

/**
 * WordPress 序列化函数兼容层 + post / user / comment / term meta 读写函数层。
 *
 * 序列化函数对照 wp-includes/functions.php；meta 读写按对象类型与存放位置分组：
 * 独立 meta 用 WP 核心同名函数（get_post_meta 等），wnd_meta 数组子键用 wkr_ 前缀
 * （wkr_get_post_meta 等，对齐插件 wnd_get_* 的语义）。两组都是对 PostMeta / UserMeta /
 * CommentMeta / TermMeta 表类的薄封装，业务代码统一走函数，不直接 new 表类。仅在独立
 * 服务中使用：与 WordPress 核心同时加载会产生同名函数冲突。
 *
 * 四种对象的独立 meta 读函数都走 MetaDataLoader 的请求内缓存，缓存组取各自表类的
 * CACHE_GROUP 常量；写与删仍走表类，写库成功后清掉 runtime。comment / term 没有
 * 结果集的批量预热链路，未预热时按对象单查一次并回填。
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

/**
 * 读取独立 post meta，对齐 WP get_post_meta 的签名与语义。
 *
 * 走 MetaDataLoader 的请求内缓存，与 PostDataLoader 的预热共用同一 cache_group：
 * 列表预热过的 post 在本函数直接命中，不再逐条查库；未预热时按 post 单查并回填。
 * 读全量再按 key 取值，$single 语义与 Meta::getValue() 一致。
 *
 * @param int    $postId 文章 ID。
 * @param string $key    meta 键名。
 * @param bool   $single true 返回单值（未命中 null），false 返回该键全部值的数组。
 * @return mixed 已经反序列化还原的值。
 */
function get_post_meta( int $postId, string $key, bool $single = true ): mixed {
	$loader = new MetaDataLoader( new PostMeta(), array(
		'field'       => 'post_id',
		'cache_group' => PostMeta::CACHE_GROUP,
	) );

	return $loader->meta( $postId, $key, $single );
}

/**
 * 写入独立 post meta，同键已有行则全部更新，没有则插入。
 *
 * @param int    $postId 文章 ID。
 * @param string $key    meta 键名。
 * @param mixed  $value  值，数组与对象自动序列化。
 * @return int 插入时为新行主键；更新时为受影响行数，值未变时为 0。
 */
function update_post_meta( int $postId, string $key, mixed $value ): int {
	return ( new PostMeta() )->setValue( $postId, $key, $value );
}

/**
 * 删除独立 post meta 的一个键及其全部行。
 *
 * @param int    $postId 文章 ID。
 * @param string $key    meta 键名。
 * @return int 删除的行数，0 表示没有匹配行。
 */
function delete_post_meta( int $postId, string $key ): int {
	return ( new PostMeta() )->deleteValue( $postId, $key );
}

/**
 * 读取独立 user meta，对齐 WP get_user_meta 的签名与语义。
 *
 * 走 MetaDataLoader 的请求内缓存，与 UserDataLoader 的预热共用同一 cache_group，
 * 语义与 get_post_meta() 对称。
 *
 * @param int    $userId 用户 ID。
 * @param string $key    meta 键名。
 * @param bool   $single true 返回单值（未命中 null），false 返回该键全部值的数组。
 * @return mixed 已经反序列化还原的值。
 */
function get_user_meta( int $userId, string $key, bool $single = true ): mixed {
	$loader = new MetaDataLoader( new UserMeta(), array(
		'field'       => 'user_id',
		'cache_group' => UserMeta::CACHE_GROUP,
	) );

	return $loader->meta( $userId, $key, $single );
}

/**
 * 写入独立 user meta，同键已有行则全部更新，没有则插入。
 *
 * @param int    $userId 用户 ID。
 * @param string $key    meta 键名。
 * @param mixed  $value  值，数组与对象自动序列化。
 * @return int 插入时为新行主键；更新时为受影响行数，值未变时为 0。
 */
function update_user_meta( int $userId, string $key, mixed $value ): int {
	return ( new UserMeta() )->setValue( $userId, $key, $value );
}

/**
 * 删除独立 user meta 的一个键及其全部行。
 *
 * @param int    $userId 用户 ID。
 * @param string $key    meta 键名。
 * @return int 删除的行数，0 表示没有匹配行。
 */
function delete_user_meta( int $userId, string $key ): int {
	return ( new UserMeta() )->deleteValue( $userId, $key );
}

/**
 * 读取独立 comment meta，对齐 WP get_comment_meta 的签名与语义。
 *
 * @param int    $commentId 评论 ID。
 * @param string $key       meta 键名。
 * @param bool   $single    true 返回单值（未命中 null），false 返回该键全部值的数组。
 * @return mixed 已经反序列化还原的值。
 */
function get_comment_meta( int $commentId, string $key, bool $single = true ): mixed {
	$loader = new MetaDataLoader( new CommentMeta(), array(
		'field'       => 'comment_id',
		'cache_group' => CommentMeta::CACHE_GROUP,
	) );

	return $loader->meta( $commentId, $key, $single );
}

/**
 * 写入独立 comment meta，同键已有行则全部更新，没有则插入。
 *
 * @param int    $commentId 评论 ID。
 * @param string $key       meta 键名。
 * @param mixed  $value     值，数组与对象自动序列化。
 * @return int 插入时为新行主键；更新时为受影响行数，值未变时为 0。
 */
function update_comment_meta( int $commentId, string $key, mixed $value ): int {
	return ( new CommentMeta() )->setValue( $commentId, $key, $value );
}

/**
 * 删除独立 comment meta 的一个键及其全部行。
 *
 * @param int    $commentId 评论 ID。
 * @param string $key       meta 键名。
 * @return int 删除的行数，0 表示没有匹配行。
 */
function delete_comment_meta( int $commentId, string $key ): int {
	return ( new CommentMeta() )->deleteValue( $commentId, $key );
}

/**
 * 读取独立 term meta，对齐 WP get_term_meta 的签名与语义。
 *
 * @param int    $termId 条目 ID。
 * @param string $key    meta 键名。
 * @param bool   $single true 返回单值（未命中 null），false 返回该键全部值的数组。
 * @return mixed 已经反序列化还原的值。
 */
function get_term_meta( int $termId, string $key, bool $single = true ): mixed {
	$loader = new MetaDataLoader( new TermMeta(), array(
		'field'       => 'term_id',
		'cache_group' => TermMeta::CACHE_GROUP,
	) );

	return $loader->meta( $termId, $key, $single );
}

/**
 * 写入独立 term meta，同键已有行则全部更新，没有则插入。
 *
 * @param int    $termId 条目 ID。
 * @param string $key    meta 键名。
 * @param mixed  $value  值，数组与对象自动序列化。
 * @return int 插入时为新行主键；更新时为受影响行数，值未变时为 0。
 */
function update_term_meta( int $termId, string $key, mixed $value ): int {
	return ( new TermMeta() )->setValue( $termId, $key, $value );
}

/**
 * 删除独立 term meta 的一个键及其全部行。
 *
 * @param int    $termId 条目 ID。
 * @param string $key    meta 键名。
 * @return int 删除的行数，0 表示没有匹配行。
 */
function delete_term_meta( int $termId, string $key ): int {
	return ( new TermMeta() )->deleteValue( $termId, $key );
}

/**
 * 读取 wnd_meta 数组的子键，对齐插件 wnd_get_post_meta 的语义。
 *
 * 复用 get_post_meta() 的 loader 链路读整行 wnd_meta，再取子键，与列表预热
 * 共用同一缓存组；子键不存在、值不是数组时返回 null，语义与 Meta::getWndMeta()
 * 一致。
 *
 * @param int    $postId 文章 ID。
 * @param string $key    wnd_meta 数组内的子键。
 * @return mixed 子键值，wnd_meta 行不存在、值不是数组或子键不存在时为 null。
 */
function wkr_get_post_meta( int $postId, string $key ): mixed {
	$wndMeta = get_post_meta( $postId, 'wnd_meta' );

	return is_array( $wndMeta ) ? ( $wndMeta[ $key ] ?? null ) : null;
}

/**
 * 写入 wnd_meta 数组的子键，保留同数组其他子键。
 *
 * @param int    $postId 文章 ID。
 * @param string $key    wnd_meta 数组内的子键。
 * @param mixed  $value  值，数组与对象由表类负责序列化。
 * @return int 新写入时为 meta 行主键；值未变时为 0。
 */
function wkr_update_post_meta( int $postId, string $key, mixed $value ): int {
	return ( new PostMeta() )->setWndMeta( $postId, $key, $value );
}

/**
 * 删除 wnd_meta 数组的子键，删空后移除整个 wnd_meta 行。
 *
 * @param int    $postId 文章 ID。
 * @param string $key    wnd_meta 数组内的子键。
 * @return int 受影响行数；子键不存在时为 0。
 */
function wkr_delete_post_meta( int $postId, string $key ): int {
	return ( new PostMeta() )->deleteWndMeta( $postId, $key );
}

/**
 * 读取 user wnd_meta 数组的子键，对齐插件 wnd_get_user_meta 的语义。
 *
 * 与 post 侧对称，复用 get_user_meta() 的 loader 链路读整行 wnd_meta 再取子键。
 *
 * @param int    $userId 用户 ID。
 * @param string $key    wnd_meta 数组内的子键。
 * @return mixed 子键值，wnd_meta 行不存在、值不是数组或子键不存在时为 null。
 */
function wkr_get_user_meta( int $userId, string $key ): mixed {
	$wndMeta = get_user_meta( $userId, 'wnd_meta' );

	return is_array( $wndMeta ) ? ( $wndMeta[ $key ] ?? null ) : null;
}

/**
 * 写入 user wnd_meta 数组的子键，保留同数组其他子键。
 *
 * @param int    $userId 用户 ID。
 * @param string $key    wnd_meta 数组内的子键。
 * @param mixed  $value  值，数组与对象由表类负责序列化。
 * @return int 新写入时为 meta 行主键；值未变时为 0。
 */
function wkr_update_user_meta( int $userId, string $key, mixed $value ): int {
	return ( new UserMeta() )->setWndMeta( $userId, $key, $value );
}

/**
 * 删除 user wnd_meta 数组的子键，删空后移除整个 wnd_meta 行。
 *
 * @param int    $userId 用户 ID。
 * @param string $key    wnd_meta 数组内的子键。
 * @return int 受影响行数；子键不存在时为 0。
 */
function wkr_delete_user_meta( int $userId, string $key ): int {
	return ( new UserMeta() )->deleteWndMeta( $userId, $key );
}

/**
 * 读取 comment wnd_meta 数组的子键，与 post / user 侧对称。
 *
 * @param int    $commentId 评论 ID。
 * @param string $key       wnd_meta 数组内的子键。
 * @return mixed 子键值，wnd_meta 行不存在、值不是数组或子键不存在时为 null。
 */
function wkr_get_comment_meta( int $commentId, string $key ): mixed {
	$wndMeta = get_comment_meta( $commentId, 'wnd_meta' );

	return is_array( $wndMeta ) ? ( $wndMeta[ $key ] ?? null ) : null;
}

/**
 * 写入 comment wnd_meta 数组的子键，保留同数组其他子键。
 *
 * @param int    $commentId 评论 ID。
 * @param string $key       wnd_meta 数组内的子键。
 * @param mixed  $value     值，数组与对象由表类负责序列化。
 * @return int 新写入时为 meta 行主键；值未变时为 0。
 */
function wkr_update_comment_meta( int $commentId, string $key, mixed $value ): int {
	return ( new CommentMeta() )->setWndMeta( $commentId, $key, $value );
}

/**
 * 删除 comment wnd_meta 数组的子键，删空后移除整个 wnd_meta 行。
 *
 * @param int    $commentId 评论 ID。
 * @param string $key       wnd_meta 数组内的子键。
 * @return int 受影响行数；子键不存在时为 0。
 */
function wkr_delete_comment_meta( int $commentId, string $key ): int {
	return ( new CommentMeta() )->deleteWndMeta( $commentId, $key );
}

/**
 * 读取 term wnd_meta 数组的子键，与 post / user 侧对称。
 *
 * @param int    $termId 条目 ID。
 * @param string $key    wnd_meta 数组内的子键。
 * @return mixed 子键值，wnd_meta 行不存在、值不是数组或子键不存在时为 null。
 */
function wkr_get_term_meta( int $termId, string $key ): mixed {
	$wndMeta = get_term_meta( $termId, 'wnd_meta' );

	return is_array( $wndMeta ) ? ( $wndMeta[ $key ] ?? null ) : null;
}

/**
 * 写入 term wnd_meta 数组的子键，保留同数组其他子键。
 *
 * @param int    $termId 条目 ID。
 * @param string $key    wnd_meta 数组内的子键。
 * @param mixed  $value  值，数组与对象由表类负责序列化。
 * @return int 新写入时为 meta 行主键；值未变时为 0。
 */
function wkr_update_term_meta( int $termId, string $key, mixed $value ): int {
	return ( new TermMeta() )->setWndMeta( $termId, $key, $value );
}

/**
 * 删除 term wnd_meta 数组的子键，删空后移除整个 wnd_meta 行。
 *
 * @param int    $termId 条目 ID。
 * @param string $key    wnd_meta 数组内的子键。
 * @return int 受影响行数；子键不存在时为 0。
 */
function wkr_delete_term_meta( int $termId, string $key ): int {
	return ( new TermMeta() )->deleteWndMeta( $termId, $key );
}
