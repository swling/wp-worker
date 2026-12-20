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

/**
 * 建只含四类 meta 表的内存库，供 meta 读写函数测试。
 */
function metaFunctionFixture(): void {
	$medoo = new App\DB\LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'prefix'   => 'wp_',
			'logging'  => true,
		)
	);
	$GLOBALS['wpdb'] = new App\DB\Table\Wpdb( $medoo, 'wp_', 'utf8mb4' );

	$medoo->exec( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_commentmeta ( meta_id INTEGER PRIMARY KEY AUTOINCREMENT, comment_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_termmeta ( meta_id INTEGER PRIMARY KEY AUTOINCREMENT, term_id INTEGER, meta_key TEXT, meta_value TEXT )' );

	// 每次重建内存库都清掉请求内缓存，避免上一用例的 runtime / 行读缓存串到本用例。
	App\Cache\ObjectCache::resetRuntime();
	App\DB\RequestRowCache::reset();
}

test( '独立 post meta 函数读写删：对齐 WP 同名语义，值与数组往返', function (): void {
	metaFunctionFixture();

	assertSame( null, get_post_meta( 7, 'views' ) );
	assertSame( array(), get_post_meta( 7, 'views', false ) );

	update_post_meta( 7, 'views', '5' );
	assertSame( '5', get_post_meta( 7, 'views' ) );
	assertSame( array( '5' ), get_post_meta( 7, 'views', false ) );

	update_post_meta( 7, 'views', '9' );
	assertSame( '9', get_post_meta( 7, 'views' ), '同键更新覆盖旧值' );

	update_post_meta( 7, 'data', array( 'a' => 1 ) );
	assertSame( array( 'a' => 1 ), get_post_meta( 7, 'data' ), '数组值自动序列化往返' );

	assertSame( 1, delete_post_meta( 7, 'views' ) );
	assertSame( null, get_post_meta( 7, 'views' ) );
} );

test( '独立 user meta 函数读写删：与 post meta 隔离', function (): void {
	metaFunctionFixture();

	update_user_meta( 7, 'locale', 'zh_CN' );
	assertSame( 'zh_CN', get_user_meta( 7, 'locale' ) );
	assertSame( null, get_post_meta( 7, 'locale' ), 'user meta 不落在 postmeta 表' );

	update_user_meta( 7, 'locale', 'en_US' );
	assertSame( 'en_US', get_user_meta( 7, 'locale' ) );
	assertSame( 1, delete_user_meta( 7, 'locale' ) );
	assertSame( null, get_user_meta( 7, 'locale' ) );
} );

test( 'wnd post meta 函数读写子键：保留同数组其他子键，删空后移除整行', function (): void {
	metaFunctionFixture();

	assertSame( null, wkr_get_post_meta( 7, '_thumbnail_id' ) );

	wkr_update_post_meta( 7, '_thumbnail_id', 55 );
	wkr_update_post_meta( 7, 'file', 66 );
	assertSame( 55, wkr_get_post_meta( 7, '_thumbnail_id' ) );
	assertSame( 66, wkr_get_post_meta( 7, 'file' ) );
	assertSame( null, get_post_meta( 7, '_thumbnail_id' ), '子键不写成独立 postmeta 行' );

	$wndMeta = get_post_meta( 7, 'wnd_meta' );
	assertSame( array( '_thumbnail_id' => 55, 'file' => 66 ), $wndMeta, '两个子键共存于同一个 wnd_meta 数组' );

	wkr_delete_post_meta( 7, '_thumbnail_id' );
	assertSame( null, wkr_get_post_meta( 7, '_thumbnail_id' ) );
	assertSame( 66, wkr_get_post_meta( 7, 'file' ), '删一个子键不影响另一个' );

	wkr_delete_post_meta( 7, 'file' );
	assertSame( null, get_post_meta( 7, 'wnd_meta' ), '删空后整行移除' );
} );

test( 'wnd user meta 函数读写子键：与 post 侧隔离', function (): void {
	metaFunctionFixture();

	wkr_update_user_meta( 7, 'avatar', 88 );
	assertSame( 88, wkr_get_user_meta( 7, 'avatar' ) );
	assertSame( null, wkr_get_post_meta( 7, 'avatar' ), 'user wnd_meta 不落在 postmeta 表' );

	assertSame( 1, wkr_delete_user_meta( 7, 'avatar' ) );
	assertSame( null, wkr_get_user_meta( 7, 'avatar' ) );
} );

test( '独立 meta 函数命中预热缓存：预热后读取不再查库', function (): void {
	metaFunctionFixture();
	App\Cache\ObjectCache::resetRuntime();

	update_post_meta( 7, 'color', 'blue' );
	update_user_meta( 7, 'locale', 'zh_CN' );

	( new App\DB\Loader\MetaDataLoader( new App\DB\Table\PostMeta(), array(
		'field'       => 'post_id',
		'cache_group' => App\DB\Table\PostMeta::CACHE_GROUP,
	) ) )->prime( array( 7 ) );
	( new App\DB\Loader\MetaDataLoader( new App\DB\Table\UserMeta(), array(
		'field'       => 'user_id',
		'cache_group' => App\DB\Table\UserMeta::CACHE_GROUP,
	) ) )->prime( array( 7 ) );

	$medoo = $GLOBALS['wpdb']->medoo();
	$medoo->resetLog();

	assertSame( 'blue', get_post_meta( 7, 'color' ) );
	assertSame( 'zh_CN', get_user_meta( 7, 'locale' ) );
	assertSame( 'blue', get_post_meta( 7, 'color', true ), '同键重复读同样命中' );
	assertSame( 0, $medoo->queryCount(), '预热命中后三个读取函数都不查库' );
} );

test( 'wnd 子键读函数命中预热并复用同一份 runtime', function (): void {
	metaFunctionFixture();
	App\Cache\ObjectCache::resetRuntime();

	wkr_update_post_meta( 7, '_thumbnail_id', 55 );
	wkr_update_post_meta( 7, 'file', 66 );
	wkr_update_user_meta( 7, 'avatar', 88 );

	( new App\DB\Loader\MetaDataLoader( new App\DB\Table\PostMeta(), array(
		'field'       => 'post_id',
		'cache_group' => App\DB\Table\PostMeta::CACHE_GROUP,
	) ) )->prime( array( 7 ) );
	( new App\DB\Loader\MetaDataLoader( new App\DB\Table\UserMeta(), array(
		'field'       => 'user_id',
		'cache_group' => App\DB\Table\UserMeta::CACHE_GROUP,
	) ) )->prime( array( 7 ) );

	$medoo = $GLOBALS['wpdb']->medoo();
	$medoo->resetLog();

	assertSame( 55, wkr_get_post_meta( 7, '_thumbnail_id' ) );
	assertSame( 66, wkr_get_post_meta( 7, 'file' ) );
	assertSame( 88, wkr_get_user_meta( 7, 'avatar' ) );
	assertSame( 0, $medoo->queryCount(), 'wnd 子键读函数走 loader，预热后不再查库' );

	assertSame( null, wkr_get_post_meta( 7, 'not_exists' ), '子键不存在仍返回 null' );
} );

test( 'wnd 子键写后 runtime 失效：读函数拿到新值', function (): void {
	metaFunctionFixture();
	App\Cache\ObjectCache::resetRuntime();

	wkr_update_post_meta( 7, 'file', 11 );
	assertSame( 11, wkr_get_post_meta( 7, 'file' ), '首次读回填 runtime' );

	wkr_update_post_meta( 7, 'file', 22 );
	assertSame( 22, wkr_get_post_meta( 7, 'file' ), '写后清掉 runtime，不读旧值' );

	wkr_delete_post_meta( 7, 'file' );
	assertSame( null, wkr_get_post_meta( 7, 'file' ), '删后同样不读旧值' );
} );

test( '独立 meta 函数未预热时单查并回填：第二次读不再查库', function (): void {
	metaFunctionFixture();
	App\Cache\ObjectCache::resetRuntime();

	update_post_meta( 7, 'color', 'blue' );
	update_user_meta( 7, 'locale', 'zh_CN' );

	$medoo = $GLOBALS['wpdb']->medoo();
	$medoo->resetLog();

	assertSame( 'blue', get_post_meta( 7, 'color' ) );
	assertSame( 1, $medoo->queryCount(), '未命中时按 post 单查一次并回填' );

	$medoo->resetLog();

	assertSame( 'blue', get_post_meta( 7, 'color' ) );
	assertSame( 'zh_CN', get_user_meta( 7, 'locale' ) );
	assertSame( 1, $medoo->queryCount(), 'post 命中 runtime；user 首次读单查一次' );

	$medoo->resetLog();

	assertSame( 'blue', get_post_meta( 7, 'color' ) );
	assertSame( 'zh_CN', get_user_meta( 7, 'locale' ) );
	assertSame( 0, $medoo->queryCount(), '两侧都回填后重复读不再查库' );
} );

test( '独立 comment meta 函数读写删：对齐 WP 同名语义，值与数组往返', function (): void {
	metaFunctionFixture();

	assertSame( null, get_comment_meta( 7, 'rating' ) );
	assertSame( array(), get_comment_meta( 7, 'rating', false ) );

	update_comment_meta( 7, 'rating', '5' );
	assertSame( '5', get_comment_meta( 7, 'rating' ) );
	assertSame( array( '5' ), get_comment_meta( 7, 'rating', false ) );

	update_comment_meta( 7, 'rating', '9' );
	assertSame( '9', get_comment_meta( 7, 'rating' ), '同键更新覆盖旧值' );

	update_comment_meta( 7, 'data', array( 'a' => 1 ) );
	assertSame( array( 'a' => 1 ), get_comment_meta( 7, 'data' ), '数组值自动序列化往返' );

	assertSame( 1, delete_comment_meta( 7, 'rating' ) );
	assertSame( null, get_comment_meta( 7, 'rating' ) );
} );

test( '独立 term meta 函数读写删：与 comment 及其他对象隔离', function (): void {
	metaFunctionFixture();

	update_term_meta( 7, 'color', 'green' );
	assertSame( 'green', get_term_meta( 7, 'color' ) );
	assertSame( null, get_comment_meta( 7, 'color' ), 'term meta 不落在 commentmeta 表' );
	assertSame( null, get_post_meta( 7, 'color' ), 'term meta 不落在 postmeta 表' );

	update_term_meta( 7, 'color', 'blue' );
	assertSame( 'blue', get_term_meta( 7, 'color' ) );
	assertSame( 1, delete_term_meta( 7, 'color' ) );
	assertSame( null, get_term_meta( 7, 'color' ) );
} );

test( 'wnd comment meta 函数读写子键：保留同数组其他子键，删空后移除整行', function (): void {
	metaFunctionFixture();

	assertSame( null, wkr_get_comment_meta( 7, 'score' ) );

	wkr_update_comment_meta( 7, 'score', 55 );
	wkr_update_comment_meta( 7, 'flag', 66 );
	assertSame( 55, wkr_get_comment_meta( 7, 'score' ) );
	assertSame( 66, wkr_get_comment_meta( 7, 'flag' ) );
	assertSame( null, get_comment_meta( 7, 'score' ), '子键不写成独立 commentmeta 行' );

	$wndMeta = get_comment_meta( 7, 'wnd_meta' );
	assertSame( array( 'score' => 55, 'flag' => 66 ), $wndMeta, '两个子键共存于同一个 wnd_meta 数组' );

	wkr_delete_comment_meta( 7, 'score' );
	assertSame( null, wkr_get_comment_meta( 7, 'score' ) );
	assertSame( 66, wkr_get_comment_meta( 7, 'flag' ), '删一个子键不影响另一个' );

	wkr_delete_comment_meta( 7, 'flag' );
	assertSame( null, get_comment_meta( 7, 'wnd_meta' ), '删空后整行移除' );
} );

test( 'wnd term meta 函数读写子键：与 comment 侧隔离', function (): void {
	metaFunctionFixture();

	wkr_update_term_meta( 7, 'icon', 88 );
	assertSame( 88, wkr_get_term_meta( 7, 'icon' ) );
	assertSame( null, wkr_get_comment_meta( 7, 'icon' ), 'term wnd_meta 不落在 commentmeta 表' );

	assertSame( 1, wkr_delete_term_meta( 7, 'icon' ) );
	assertSame( null, wkr_get_term_meta( 7, 'icon' ) );
} );

test( 'comment / term meta 读函数命中 runtime：重复读不再查库，写后失效', function (): void {
	metaFunctionFixture();
	App\Cache\ObjectCache::resetRuntime();

	update_comment_meta( 7, 'rating', '5' );
	update_term_meta( 7, 'color', 'green' );

	$medoo = $GLOBALS['wpdb']->medoo();
	$medoo->resetLog();

	assertSame( '5', get_comment_meta( 7, 'rating' ) );
	assertSame( 'green', get_term_meta( 7, 'color' ) );
	assertSame( 2, $medoo->queryCount(), '未命中时两侧各单查一次' );

	$medoo->resetLog();

	assertSame( '5', get_comment_meta( 7, 'rating' ) );
	assertSame( 'green', get_term_meta( 7, 'color' ) );
	assertSame( 0, $medoo->queryCount(), '回填后重复读不再查库' );

	update_comment_meta( 7, 'rating', '9' );
	assertSame( '9', get_comment_meta( 7, 'rating' ), '写后清掉 runtime，不读旧值' );

	wkr_update_term_meta( 7, 'icon', 88 );
	assertSame( 88, wkr_get_term_meta( 7, 'icon' ), 'wnd 子键首次读走 loader 回填' );
	wkr_update_term_meta( 7, 'icon', 99 );
	assertSame( 99, wkr_get_term_meta( 7, 'icon' ), 'wnd 子键写后同样读到新值' );
} );
