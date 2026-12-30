<?php
declare( strict_types=1 );

use App\Cache\Backend\CacheBackendFactory;
use App\Cache\Invalidator;
use App\Cache\ObjectCache;
use App\Config;
use App\DB\Loader\MetaDataLoader;
use App\DB\Row;
use App\DB\Rows;
use App\DB\Table\PostMeta;
use Medoo\Medoo;

/**
 * 构造 postmeta 的 MetaDataLoader，供持久缓存回归用例复用。
 *
 * @return MetaDataLoader postmeta 读取器。
 */
function makePostMetaLoader(): MetaDataLoader {
	return new MetaDataLoader( new PostMeta() );
}

/**
 * 清空请求内缓存，模拟进入下一个请求。
 *
 * @return void 无返回值。
 */
function resetMetaRequestCaches(): void {
	resetCacheState();
}

test( '详情页读 meta 跨请求命中持久缓存，后端启用时不再查库', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		update_post_meta( 7, 'color', 'blue' );
		$medoo = $GLOBALS['wpdb']->medoo();
		$medoo->resetLog();

		assertSame( 'blue', makePostMetaLoader()->getMeta( 7, 'color' ) );
		assertSame( 1, $medoo->queryCount(), '首次读查库一次并回填持久缓存' );

		resetMetaRequestCaches();
		$medoo->resetLog();

		assertSame( 'blue', makePostMetaLoader()->getMeta( 7, 'color' ) );
		assertSame( 0, $medoo->queryCount(), '跨请求命中持久缓存，不再查库' );
		assertContains( 'get', $backend->calls );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'meta 写路径按对象 ID 精确失效：各写入口跨请求读到新值，不影响其它对象', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		update_post_meta( 7, 'color', 'blue' );
		update_post_meta( 8, 'color', 'green' );
		update_user_meta( 7, 'locale', 'zh_CN' );
		update_comment_meta( 7, 'rating', '5' );
		update_term_meta( 7, 'icon', 'a' );

		makePostMetaLoader()->prime( array( 7, 8 ) );
		get_user_meta( 7, 'locale' );
		get_comment_meta( 7, 'rating' );
		get_term_meta( 7, 'icon' );

		$backend->calls = array();
		update_post_meta( 7, 'color', 'red' );
		assertSame( 1, count( array_keys( $backend->calls, 'delete', true ) ), '按对象 ID 精确删除一个组键' );
		assertSame( 0, count( array_filter( $backend->calls, static fn ( string $call ): bool => str_starts_with( $call, 'flushByPrefix:' ) ) ), '不整组清空' );

		resetMetaRequestCaches();
		$medoo = $GLOBALS['wpdb']->medoo();
		$medoo->resetLog();
		assertSame( 'red', makePostMetaLoader()->getMeta( 7, 'color' ) );
		assertSame( 1, $medoo->queryCount(), 'post 7 缓存已失效，重新查库' );

		$medoo->resetLog();
		assertSame( 'green', makePostMetaLoader()->getMeta( 8, 'color' ) );
		assertSame( 0, $medoo->queryCount(), 'post 8 缓存未受影响' );

		delete_post_meta( 8, 'color' );
		resetMetaRequestCaches();
		assertSame( null, makePostMetaLoader()->getMeta( 8, 'color' ) );

		wkr_update_post_meta( 7, 'file', 55 );
		resetMetaRequestCaches();
		assertSame( 55, wkr_get_post_meta( 7, 'file' ) );

		wkr_delete_post_meta( 7, 'file' );
		resetMetaRequestCaches();
		assertSame( null, wkr_get_post_meta( 7, 'file' ) );

		( new PostMeta() )->delete( array( 'post_id' => 7 ) );
		resetMetaRequestCaches();
		assertSame( array(), makePostMetaLoader()->getMeta( 7 ) );

		update_user_meta( 7, 'locale', 'en_US' );
		resetMetaRequestCaches();
		assertSame( 'en_US', get_user_meta( 7, 'locale' ) );

		delete_comment_meta( 7, 'rating' );
		resetMetaRequestCaches();
		assertSame( null, get_comment_meta( 7, 'rating' ) );

		wkr_update_term_meta( 7, 'icon', 'b' );
		resetMetaRequestCaches();
		assertSame( 'b', wkr_get_term_meta( 7, 'icon' ) );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'meta 按主键写写前反查对象 ID 精确失效组缓存', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		update_post_meta( 7, 'color', 'blue' );
		update_post_meta( 8, 'color', 'green' );
		makePostMetaLoader()->prime( array( 7, 8 ) );

		$rows   = ( new PostMeta() )->row->select( array( 'post_id' => 7 ), array( 'meta_id' ) );
		$metaId = (int) $rows[0]['meta_id'];
		$backend->calls = array();
		( new PostMeta() )->delete( array( 'meta_id' => $metaId ) );

		assertSame( 1, count( array_keys( $backend->calls, 'delete', true ) ), '按反查到的对象 ID 精确删除一个组键' );
		assertSame( 0, count( array_filter( $backend->calls, static fn ( string $call ): bool => str_starts_with( $call, 'flushByPrefix:' ) ) ), '不整组清空' );

		resetMetaRequestCaches();
		$medoo = $GLOBALS['wpdb']->medoo();
		$medoo->resetLog();
		assertSame( null, makePostMetaLoader()->getMeta( 7, 'color' ) );
		assertSame( 'green', makePostMetaLoader()->getMeta( 8, 'color' ) );
		assertSame( 1, $medoo->queryCount(), '仅 post 7 缓存失效，post 8 仍命中' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'prime 只查未命中持久缓存的对象 ID', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		update_post_meta( 7, 'color', 'blue' );
		update_post_meta( 8, 'color', 'green' );

		makePostMetaLoader()->getMeta( 7 );
		resetMetaRequestCaches();
		$medoo = $GLOBALS['wpdb']->medoo();
		$medoo->resetLog();

		makePostMetaLoader()->prime( array( 7, 8 ) );
		assertSame( 1, $medoo->queryCount(), '仅 miss 的 post 8 查库一次' );

		$medoo->resetLog();
		assertSame( 'blue', makePostMetaLoader()->getMeta( 7, 'color' ) );
		assertSame( 'green', makePostMetaLoader()->getMeta( 8, 'color' ) );
		assertSame( 0, $medoo->queryCount(), '预热后两个对象都命中缓存' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '缓存 ttl 非正时 MetaDataLoader 退回请求内缓存', function (): void {
	metaFunctionFixture();
	$config                 = fixtureConfig();
	$config['cache']['ttl'] = 0;
	useConfig( Config::fromArray( $config ) );
	CacheBackendFactory::setBackend( null );

	update_post_meta( 7, 'color', 'blue' );
	resetMetaRequestCaches();
	$medoo = $GLOBALS['wpdb']->medoo();
	$medoo->resetLog();

	assertSame( 'blue', makePostMetaLoader()->getMeta( 7, 'color' ) );
	assertSame( 1, $medoo->queryCount(), '首次读查库一次' );

	assertSame( 'blue', makePostMetaLoader()->getMeta( 7, 'color' ) );
	assertSame( 1, $medoo->queryCount(), '同请求重复读命中 runtime' );

	resetMetaRequestCaches();
	assertSame( 'blue', makePostMetaLoader()->getMeta( 7, 'color' ) );
	assertSame( 2, $medoo->queryCount(), 'ttl 非正不写持久层，跨请求重新查库' );
} );

test( '持久缓存开关收在 ObjectCache：ttl 非正不访问后端，expire=0 取全局 cache.ttl', function (): void {
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	$config                 = fixtureConfig();
	$config['cache']['ttl'] = 0;
	useConfig( Config::fromArray( $config ) );

	try {
		ObjectCache::resetRuntime();
		ObjectCache::set( 'k', 'v', 'g', 0 );
		$found = false;
		assertSame( 'v', ObjectCache::get( 'k', 'g', $found ) );
		assertTrue( $found );
		ObjectCache::delete( 'k', 'g' );
		assertSame( array(), $backend->calls, 'ttl 非正时不访问注入的后端' );

		$config['cache']['ttl'] = 300;
		useConfig( Config::fromArray( $config ) );
		ObjectCache::resetRuntime();
		ObjectCache::set( 'k', 'v', 'g', 0 );
		assertSame( 1, count( array_keys( $backend->calls, 'set', true ) ), 'ttl 为正时 expire=0 仍写后端' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '任意 Rows 子类声明身份缓存组后自动精确失效', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$table = new class extends Rows {
			public const CACHE_GROUP = 'wkr_test_group';

			protected string $table      = 'postmeta';
			protected string $object     = 'test_row_cache';
			protected string $primaryKey = 'meta_id';
			protected string $idColumn   = 'post_id';
		};

		ObjectCache::set( 7, array( 'color' => 'blue' ), 'wkr_test_group', 300 );
		ObjectCache::set( 8, array( 'color' => 'green' ), 'wkr_test_group', 300 );
		$backend->calls = array();

		$table->insert( array( 'post_id' => 7, 'meta_key' => 'color', 'meta_value' => 'red' ) );
		assertSame( 1, count( array_keys( $backend->calls, 'delete', true ) ), '按声明的身份字段精确删除一个键' );

		resetMetaRequestCaches();
		$found = false;
		assertSame( false, ObjectCache::get( 7, 'wkr_test_group', $found ) );
		assertFalse( $found );
		$found = false;
		assertSame( array( 'color' => 'green' ), ObjectCache::get( 8, 'wkr_test_group', $found ) );
		assertTrue( $found, '其它身份缓存保持命中' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'Rows 条件含非标量元素时按反查对象 ID 精确失效组缓存', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$table = new class extends Rows {
			public const CACHE_GROUP = 'wkr_test_group';

			protected string $table      = 'postmeta';
			protected string $object     = 'test_row_cache';
			protected string $primaryKey = 'meta_id';
			protected string $idColumn   = 'post_id';
		};

		$table->insert( array( 'post_id' => 7, 'meta_key' => 'color', 'meta_value' => 'blue' ) );
		$table->insert( array( 'post_id' => 8, 'meta_key' => 'color', 'meta_value' => 'green' ) );
		ObjectCache::set( 7, array( 'color' => 'blue' ), 'wkr_test_group', 300 );
		ObjectCache::set( 8, array( 'color' => 'green' ), 'wkr_test_group', 300 );

		$affected = $table->update(
			array( 'meta_value' => 'red' ),
			array( 'post_id' => array( 7, Medoo::raw( '8' ) ) )
		);
		assertSame( 2, $affected );

		resetMetaRequestCaches();
		$found = false;
		ObjectCache::get( 7, 'wkr_test_group', $found );
		assertFalse( $found, '操作符条件写后整组清空，7 不残留旧缓存' );
		$found = false;
		ObjectCache::get( 8, 'wkr_test_group', $found );
		assertFalse( $found, '8 不残留旧缓存' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'Row::select 多行结果默认按表代际缓存，写后同请求与跨请求均失效', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$table = new class extends Row {
			protected string $table      = 'postmeta';
			protected string $object     = 'test_select_cache';
			protected string $primaryKey = 'meta_id';
		};
		$medoo = $GLOBALS['wpdb']->medoo();
		$table->insert( array( 'post_id' => 7, 'meta_key' => 'color', 'meta_value' => 'blue' ) );
		$medoo->resetLog();

		$rows = $table->select( array( 'post_id' => 7 ) );
		assertSame( 1, count( $rows ), '首次读查库一行' );
		assertSame( 1, $medoo->queryCount(), '首次读查库一次' );

		$medoo->resetLog();
		assertSame( $rows, $table->select( array( 'post_id' => 7 ) ) );
		assertSame( 0, $medoo->queryCount(), '同请求命中多行结果缓存' );

		resetMetaRequestCaches();
		$medoo->resetLog();
		assertSame( $rows, $table->select( array( 'post_id' => 7 ) ) );
		assertSame( 0, $medoo->queryCount(), '跨请求命中持久缓存' );

		$table->insert( array( 'post_id' => 7, 'meta_key' => 'size', 'meta_value' => 'L' ) );
		$medoo->resetLog();
		assertSame( 2, count( $table->select( array( 'post_id' => 7 ) ) ), '写后读到新行' );
		assertSame( 1, $medoo->queryCount(), '写后按表代际失效' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '显式关闭多行结果缓存的表与含 Medoo::raw 的条件不走缓存', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$plain = new class extends Row {
			protected string $table                = 'postmeta';
			protected string $object               = 'test_select_disabled';
			protected string $primaryKey           = 'meta_id';
			protected bool $persistentSelectCache = false;
		};
		$raw = new class extends Row {
			protected string $table      = 'postmeta';
			protected string $object     = 'test_select_raw';
			protected string $primaryKey = 'meta_id';
		};
		$plain->insert( array( 'post_id' => 7, 'meta_key' => 'color', 'meta_value' => 'blue' ) );
		$medoo = $GLOBALS['wpdb']->medoo();

		$medoo->resetLog();
		$plain->select( array( 'post_id' => 7 ) );
		$plain->select( array( 'post_id' => 7 ) );
		assertSame( 2, $medoo->queryCount(), '关闭开关的表每次查库' );

		$medoo->resetLog();
		$raw->select( array( 'post_id' => Medoo::raw( '7' ) ) );
		$raw->select( array( 'post_id' => Medoo::raw( '7' ) ) );
		assertSame( 2, $medoo->queryCount(), '含 Medoo::raw 的条件跳过缓存' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'Row::select 缓存键保留标量类型，避免类型碰撞', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$table = new class extends Row {
			protected string $table      = 'postmeta';
			protected string $object     = 'test_select_type';
			protected string $primaryKey = 'meta_id';
		};
		$table->insert( array( 'post_id' => 7, 'meta_key' => 'color', 'meta_value' => 'blue' ) );
		$backend->calls = array();

		$table->select( array( 'post_id' => 7 ) );
		$table->select( array( 'post_id' => '7' ) );
		assertSame( 2, count( array_keys( $backend->calls, 'set', true ) ), '整数与字符串条件各自缓存，键不碰撞' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'Row::select 不同列白名单复用同一份全列缓存', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$table = new class extends Row {
			protected string $table      = 'postmeta';
			protected string $object     = 'test_select_columns';
			protected string $primaryKey = 'meta_id';
		};
		$table->insert( array( 'post_id' => 7, 'meta_key' => 'color', 'meta_value' => 'blue' ) );
		$medoo = $GLOBALS['wpdb']->medoo();

		$medoo->resetLog();
		assertSame( array( array( 'meta_key' => 'color' ) ), $table->select( array( 'post_id' => 7 ), array( 'meta_key' ) ) );
		assertSame( 1, $medoo->queryCount() );

		$medoo->resetLog();
		assertSame( array( array( 'meta_value' => 'blue' ) ), $table->select( array( 'post_id' => 7 ), array( 'meta_value' ) ) );
		assertSame( 0, $medoo->queryCount(), '不同列白名单命中同一份全列缓存' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '表代际每请求每表只从后端读一次', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$table = new class extends Row {
			protected string $table      = 'postmeta';
			protected string $object     = 'test_generation_once';
			protected string $primaryKey = 'meta_id';
		};
		$table->insert( array( 'post_id' => 7, 'meta_key' => 'color', 'meta_value' => 'blue' ) );
		$backend->calls = array();

		$table->select( array( 'post_id' => 7 ) );
		$table->select( array( 'post_id' => 7 ) );
		$table->select( array( 'post_id' => 7 ) );

		assertSame( 1, count( array_keys( $backend->calls, 'get', true ) ), '三次 select 只读取一次代际值' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '代际读取失败时跳过多行结果缓存，不命中旧代际正文', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$table = new class extends Row {
			protected string $table      = 'postmeta';
			protected string $object     = 'test_generation_failure';
			protected string $primaryKey = 'meta_id';
		};
		$table->insert( array( 'post_id' => 7, 'meta_key' => 'color', 'meta_value' => 'blue' ) );
		$table->select( array( 'post_id' => 7 ) );

		$backend->fail = true;
		resetMetaRequestCaches();
		$medoo = $GLOBALS['wpdb']->medoo();
		$medoo->resetLog();
		$table->select( array( 'post_id' => 7 ) );
		$table->select( array( 'post_id' => 7 ) );
		assertSame( 2, $medoo->queryCount(), '代际不可用时每次都查库' );

		$backend->fail = false;
		Invalidator::invalidate( 'postmeta' );
		$table->update( array( 'meta_value' => 'red' ), array( 'post_id' => 7 ) );
		resetMetaRequestCaches();
		assertSame( 'red', $table->select( array( 'post_id' => 7 ) )[0]['meta_value'] );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'prime 一批未命中 ID 用一次批量写提交后端', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		update_post_meta( 7, 'color', 'blue' );
		update_post_meta( 8, 'color', 'green' );
		$backend->calls = array();

		makePostMetaLoader()->prime( array( 7, 8 ) );
		assertSame( 1, count( $backend->batchItems ), '一批只做一次批量写' );
		assertSame( 2, count( $backend->batchItems[0] ), '两个对象 ID 一起提交' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( '持久层关闭时 invalidate 不递增后端代际', function (): void {
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	$config                 = fixtureConfig();
	$config['cache']['ttl'] = 0;
	useConfig( Config::fromArray( $config ) );

	try {
		ObjectCache::resetRuntime();
		Invalidator::invalidate( 'posts' );
		assertSame( array(), $backend->calls, 'ttl 非正时既不写对象缓存也不递增代际' );
		assertSame( 0, Invalidator::getTableGeneration( 'posts' ) );
		assertSame( array(), $backend->calls );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'MetaDataLoader 直接复用 Rows 声明的身份列与缓存组', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$table = new class extends Rows {
			public const CACHE_GROUP = 'wkr_custom_meta_group';

			protected string $table      = 'postmeta';
			protected string $object     = 'test_meta_group';
			protected string $primaryKey = 'meta_id';
			protected string $idColumn   = 'post_id';
		};
		$table->insert( array( 'post_id' => 7, 'meta_key' => 'color', 'meta_value' => 'blue' ) );

		$loader = new MetaDataLoader( $table );
		assertSame( 'blue', $loader->getMeta( 7, 'color' ), '从 Rows 读取身份列与缓存组' );
		$found = false;
		ObjectCache::get( 7, 'wkr_custom_meta_group', $found );
		assertTrue( $found, '缓存落在 Rows 声明的组中' );

		$table->delete( array( 'post_id' => 7, 'meta_key' => 'color' ) );
		resetMetaRequestCaches();
		$found = false;
		ObjectCache::get( 7, 'wkr_custom_meta_group', $found );
		assertFalse( $found, '写后失效精确命中同一组' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );

test( 'Rows 组合 Row 时透传 uniqueKeys，唯一键身份读命中行级缓存', function (): void {
	metaFunctionFixture();
	useConfig( cacheFixture() );
	$backend = new RecordingCacheBackend();
	CacheBackendFactory::setBackend( $backend );

	try {
		$table = new class extends Rows {
			public const CACHE_GROUP = 'wkr_test_unique_group';

			protected string $table      = 'postmeta';
			protected string $object     = 'test_unique_keys';
			protected string $primaryKey = 'meta_id';
			protected string $idColumn   = 'post_id';

			/** @var array<int, string|array<int, string>> */
			protected array $uniqueKeys = array( array( 'post_id', 'meta_key' ) );
		};
		$table->insert( array( 'post_id' => 7, 'meta_key' => 'color', 'meta_value' => 'blue' ) );

		$medoo = $GLOBALS['wpdb']->medoo();
		$medoo->resetLog();
		assertSame( 'blue', $table->row->find( array( 'post_id' => 7, 'meta_key' => 'color' ) )['meta_value'] );
		assertSame( 1, $medoo->queryCount(), '首次按复合唯一键读查库一次' );

		resetMetaRequestCaches();
		$medoo->resetLog();
		assertSame( 'blue', $table->row->find( array( 'post_id' => 7, 'meta_key' => 'color' ) )['meta_value'] );
		assertSame( 0, $medoo->queryCount(), '跨请求按复合唯一键读命中行级缓存' );
	} finally {
		CacheBackendFactory::setBackend( null );
	}
} );
