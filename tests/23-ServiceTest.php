<?php
declare( strict_types=1 );

use App\Auth\PasswordHash;
use App\Auth\SocialLogin;
use App\DB\LoggedMedoo;
use App\DB\Table\Options;
use App\DB\Table\PostMeta;
use App\DB\Table\Posts;
use App\DB\Table\TermRelationships;
use App\DB\Table\Terms;
use App\DB\Table\TermTaxonomy;
use App\DB\Table\UserMeta;
use App\DB\Table\Users;
use App\DB\Table\WndAuths;
use App\DB\Table\Wpdb;
use App\Http\HttpException;
use App\SiteOptions;
use App\Service\PostService;
use App\Service\PostWriteData;
use App\Service\ServiceException;
use App\Service\OptionService;
use App\Service\TermService;
use App\Service\UserService;

/**
 * 写入服务：用内存库真实表验证跨表写入与数据清洗，不经 HTTP 层。
 */

function serviceFixture(): Wpdb {
	$medoo = new LoggedMedoo(
		array(
			'type'     => 'sqlite',
			'database' => ':memory:',
			'prefix'   => 'wp_',
			'logging'  => true,
		)
	);
	$wpdb            = new Wpdb( $medoo, 'wp_', 'utf8mb4' );
	$GLOBALS['wpdb'] = $wpdb;

	$medoo->exec( 'CREATE TABLE wp_posts (
		ID INTEGER PRIMARY KEY,
		post_author INTEGER DEFAULT 0,
		post_date TEXT DEFAULT "",
		post_date_gmt TEXT DEFAULT "",
		post_content TEXT DEFAULT "",
		post_title TEXT DEFAULT "",
		post_excerpt TEXT DEFAULT "",
		post_status TEXT DEFAULT "publish",
		comment_status TEXT DEFAULT "open",
		ping_status TEXT DEFAULT "open",
		post_password TEXT DEFAULT "",
		post_name TEXT DEFAULT "",
		to_ping TEXT DEFAULT "",
		pinged TEXT DEFAULT "",
		post_modified TEXT DEFAULT "",
		post_modified_gmt TEXT DEFAULT "",
		post_content_filtered TEXT DEFAULT "",
		post_parent INTEGER DEFAULT 0,
		guid TEXT DEFAULT "",
		menu_order INTEGER DEFAULT 0,
		post_type TEXT DEFAULT "post",
		post_mime_type TEXT DEFAULT "",
		comment_count INTEGER DEFAULT 0
	)' );
	$medoo->exec( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_terms ( term_id INTEGER PRIMARY KEY, name TEXT, slug TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_term_taxonomy (
		term_taxonomy_id INTEGER PRIMARY KEY,
		term_id INTEGER,
		taxonomy TEXT,
		description TEXT DEFAULT "",
		parent INTEGER DEFAULT 0,
		count INTEGER DEFAULT 0
	)' );
	$medoo->exec( 'CREATE TABLE wp_term_relationships (
		object_id INTEGER,
		term_taxonomy_id INTEGER,
		PRIMARY KEY ( object_id, term_taxonomy_id )
	)' );
	$medoo->exec( 'CREATE TABLE wp_termmeta ( meta_id INTEGER PRIMARY KEY, term_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_users (
		ID INTEGER PRIMARY KEY,
		user_login TEXT,
		user_nicename TEXT DEFAULT "",
		user_email TEXT DEFAULT "",
		user_url TEXT DEFAULT "",
		user_registered TEXT DEFAULT "",
		user_pass TEXT DEFAULT "",
		display_name TEXT DEFAULT "",
		user_status INTEGER DEFAULT 0
	)' );
	$medoo->exec( 'CREATE TABLE wp_wnd_auths (
		ID INTEGER PRIMARY KEY,
		user_id INTEGER,
		identifier TEXT,
		type TEXT,
		credential TEXT DEFAULT "",
		time INTEGER
	)' );
	$medoo->exec( 'CREATE TABLE wp_wnd_users ( ID INTEGER PRIMARY KEY, user_id INTEGER, balance REAL DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->exec( 'CREATE TABLE wp_options (
		option_id INTEGER PRIMARY KEY,
		option_name TEXT,
		option_value TEXT,
		autoload TEXT DEFAULT "yes"
	)' );
	createPostRelatedTables( $medoo );
	SiteOptions::reset();
	// 每次重建内存库都清掉请求内缓存，避免行级缓存跨用例串读。
	resetCacheState();

	return $wpdb;
}

/**
 * 断言回调抛出指定错误码与状态的 ServiceException，可选校验 errors 的字段键列表。
 *
 * @param string             $errorCode 期望对外错误码
 * @param int                $status    期望 HTTP 状态码
 * @param Closure            $callback  触发服务调用的闭包
 * @param array<int, string> $fields    期望出现在 errors 的字段名，空表不校验
 * @return void
 */
function assertServiceError( string $errorCode, int $status, Closure $callback, array $fields = array() ): void {
	try {
		$callback();
	} catch ( ServiceException $e ) {
		assertSame( $errorCode, $e->errorCode );
		assertSame( $status, $e->status );
		if ( $fields !== array() ) {
			assertSame( $fields, array_keys( $e->errors ) );
		}
		return;
	}

	fail( '未抛出 ServiceException：' . $errorCode );
}

test( 'PostService 新建时清洗字段并写入 meta、term 关联', function (): void {
	serviceFixture();
	$service = new PostService();

	$postId = $service->create(
		PostWriteData::createFromFields(
			array(
				'post_title'        => '  Hello  ',
				'post_author'       => '7',
				'meta'              => array( 'views' => 3 ),
				'term_ids'          => array( 2, 2, -1 ),
			)
		)
	);

	assertSame( 1, $postId );
	$post = ( new Posts() )->get( $postId );
	assertSame( 'Hello', $post['post_title'] );
	assertSame( 7, $post['post_author'] );
	assertSame( 'pending', $post['post_status'] );
	assertSame( 'post', $post['post_type'] );
	assertSame( '3', ( new PostMeta() )->getValue( $postId, 'views' ) );
	assertSame( 1, count( ( new TermRelationships() )->select( array( 'object_id' => $postId ) ) ) );
} );

test( 'PostWriteData 拼错字段名立即报错，不再静默丢弃', function (): void {
	assertThrows(
		InvalidArgumentException::class,
		static fn () => PostWriteData::createFromFields( array( 'post_titl' => 'Typo' ) )
	);
	assertThrows(
		InvalidArgumentException::class,
		static fn () => PostWriteData::createFromFields( array( 'term_taxonomy_id' => array( 1 ) ) )
	);
} );

test( 'PostService 更新只改传入字段，删除清理关联与 meta', function (): void {
	serviceFixture();
	$service = new PostService();
	$postId  = $service->create( PostWriteData::createFromFields( array( 'post_title' => 'First' ) ) );

	$service->update( $postId, PostWriteData::createFromFields( array( 'post_excerpt' => ' Excerpt ' ) ) );
	$post = ( new Posts() )->get( $postId );
	assertSame( 'First', $post['post_title'] );
	assertSame( 'Excerpt', $post['post_excerpt'] );

	assertSame( 1, $service->delete( $postId ) );
	assertSame( null, ( new Posts() )->get( $postId ) );
	assertSame( array(), ( new PostMeta() )->row->select( array( 'post_id' => $postId ) ) );
} );

test( 'PostService 目标不存在抛 ServiceException：预期业务裁决可直接映射为 400', function (): void {
	serviceFixture();
	$service = new PostService();
	$fields  = PostWriteData::createFromFields( array( 'post_title' => 'Missing' ) );

	$caught = null;
	try {
		$service->update( 999, $fields );
	} catch ( ServiceException $e ) {
		$caught = $e;
	}
	assertTrue( $caught instanceof ServiceException );
	assertSame( 'post_not_found', $caught->errorCode );
	assertSame( 400, $caught->status );

	$caught = null;
	try {
		$service->restoreRevision( 999, 'publish' );
	} catch ( ServiceException $e ) {
		$caught = $e;
	}
	assertTrue( $caught instanceof ServiceException );
	assertSame( 'revision_not_found', $caught->errorCode );
	assertSame( 400, $caught->status );
} );

test( 'TermRelationships::replaceTerms 返回插入行数（无自增表 insert 返回受影响行数）', function (): void {
	serviceFixture();
	$relations = new TermRelationships();

	$objectId = 901;
	$inserted = $relations->replaceTerms( $objectId, array( 3, 5, 7 ) );

	assertSame( 3, $inserted, 'replaceTerms 应返回实际插入的行数' );
	assertSame( 3, count( $relations->select( array( 'object_id' => $objectId ) ) ) );

	assertSame( 1, $relations->replaceTerms( $objectId, array( 9 ) ), '重复元组不存在时插入计数为 1' );
	assertSame( 0, $relations->replaceTerms( $objectId, array() ), '空列表不插入任何行' );
} );

test( 'TermService 建立 term 与 term_taxonomy，删除时清掉无引用的 term', function (): void {
	serviceFixture();
	$service = new TermService();

	$termTaxonomyId = $service->create(
		array(
			'taxonomy' => 'category',
			'name'     => ' News ',
			'slug'     => 'news',
		)
	);
	$relation       = ( new TermTaxonomy() )->get( $termTaxonomyId );
	$termId         = (int) $relation['term_id'];

	assertSame( 'News', ( new Terms() )->get( $termId )['name'] );
	assertSame( 'news', ( new Terms() )->get( $termId )['slug'] );
	assertSame( 'category', $relation['taxonomy'] );

	$service->update( $termTaxonomyId, array( 'name' => 'Latest' ) );
	assertSame( 'Latest', ( new Terms() )->get( $termId )['name'] );

	assertSame( 1, $service->delete( $termTaxonomyId ) );
	assertSame( null, ( new TermTaxonomy() )->get( $termTaxonomyId ) );
	assertSame( null, ( new Terms() )->get( $termId ) );
} );

test( 'TermService 以 ServiceException 拒绝未知分类法、迁移分类法与不存在的目标', function (): void {
	serviceFixture();
	$service = new TermService();

	assertServiceError( 'unknown_taxonomy', 400, fn () => $service->create( array( 'taxonomy' => 'product', 'name' => 'Widget' ) ) );
	assertSame( 0, ( new TermTaxonomy() )->count(), '未知 taxonomy 不应写入关联行' );

	$termTaxonomyId = $service->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );
	assertServiceError( 'cannot_change_taxonomy', 400, fn () => $service->update( $termTaxonomyId, array( 'taxonomy' => 'product' ) ) );
	assertSame( 'category', ( new TermTaxonomy() )->get( $termTaxonomyId )['taxonomy'], '非法 taxonomy 不应改写关联行' );

	assertServiceError( 'term_not_found', 400, fn () => $service->update( 999, array( 'name' => 'X' ) ) );
	assertServiceError( 'term_not_found', 400, fn () => $service->delete( 999 ) );
} );

test( 'UserService 更新核心列与 usermeta，删除时一起清理', function (): void {
	serviceFixture();
	$users = new Users();
	$users->insert( array( 'ID' => 7, 'user_login' => 'author' ) );

	$service = new UserService();
	$service->update(
		7,
		array(
			'display_name' => ' Author ',
			'user_status'  => '2',
			'meta'         => array( 'locale' => 'zh_CN' ),
		)
	);

	assertSame( 'Author', $users->get( 7 )['display_name'] );
	assertSame( 2, $users->get( 7 )['user_status'] );
	assertSame( 'zh_CN', ( new UserMeta() )->getValue( 7, 'locale' ) );
	assertSame( 1, $service->delete( 7 ) );
	assertSame( null, $users->get( 7 ) );
	assertSame( array(), ( new UserMeta() )->row->select( array( 'user_id' => 7 ) ) );
} );

test( 'UserService 改密码写哈希，邮箱判重排除自身，目标不存在抛可转 400 的异常', function (): void {
	serviceFixture();
	$users = new Users();
	$users->insert( array( 'ID' => 7, 'user_login' => 'author', 'user_email' => 'author@example.com' ) );
	$users->insert( array( 'ID' => 8, 'user_login' => 'editor', 'user_email' => 'editor@example.com' ) );

	$service = new UserService();
	$service->update( 7, array( 'password' => 'new-secret' ) );
	assertTrue( PasswordHash::verifyPassword( 'new-secret', $users->get( 7 )['user_pass'] ), 'password 更新应写入哈希' );
	assertSame( '', $users->get( 8 )['user_pass'], '不应波及其它用户' );

	$service->update( 7, array( 'user_email' => 'author@example.com' ) );
	assertSame( 'author@example.com', $users->get( 7 )['user_email'], '邮箱未变时应放行' );

	assertThrows( ServiceException::class, fn () => $service->update( 7, array( 'user_email' => 'editor@example.com' ) ) );
	assertThrows( ServiceException::class, fn () => $service->update( 7, array( 'user_email' => 'bad-email' ) ) );
	assertThrows( ServiceException::class, fn () => $service->update( 999, array( 'display_name' => 'X' ) ) );
	assertThrows( ServiceException::class, fn () => $service->delete( 999 ) );
} );

test( 'OptionService 通过表类完成 upsert 与删除', function (): void {
	serviceFixture();
	$service = new OptionService();

	assertSame( 1, $service->setValue( 'site_name', 'Demo' ) );
	assertSame( 'Demo', ( new Options() )->getValue( 'site_name' ) );
	assertSame( 1, $service->setValue( 'site_name', 'New' ) );
	assertSame( 'New', ( new Options() )->getValue( 'site_name' ) );
	assertSame( 1, $service->delete( 'site_name' ) );
	assertSame( null, ( new Options() )->getValue( 'site_name' ) );
} );

test( 'OptionService 显式新建与更新分别裁决重名和缺失', function (): void {
	serviceFixture();
	$service = new OptionService();

	assertSame( 1, $service->insert( 'theme', 'Dark', 'no' ) );
	$row = ( new Options() )->find( array( 'option_name' => 'theme' ) );
	assertSame( 'no', $row['autoload'] );

	assertThrows( InvalidArgumentException::class, fn () => $service->insert( 'theme', 'Light' ) );
	assertSame( 1, $service->update( 'theme', array( 'mode' => 'dark' ) ) );
	assertSame( array( 'mode' => 'dark' ), ( new Options() )->getValue( 'theme' ) );
	assertSame( 'no', ( new Options() )->find( array( 'option_name' => 'theme' ) )['autoload'] );

	assertThrows( InvalidArgumentException::class, fn () => $service->update( 'missing', 'x' ) );
	assertSame( 1, $service->delete( 'theme' ) );
} );

test( 'OptionService 更新可改写 autoload，不传时保留原值', function (): void {
	serviceFixture();
	$service = new OptionService();
	$options = new Options();

	assertSame( 1, $service->insert( 'theme', 'Dark', 'no' ) );
	assertSame( 1, $service->update( 'theme', 'Darker', 'auto-on' ) );
	assertSame( 'auto-on', $options->find( array( 'option_name' => 'theme' ) )['autoload'] );

	assertSame( 1, $service->update( 'theme', 'Light' ) );
	assertSame( 'Light', $options->getValue( 'theme' ) );
	assertSame( 'auto-on', $options->find( array( 'option_name' => 'theme' ) )['autoload'] );
} );

test( 'PostService 生成并唯一化 post_name', function (): void {
	serviceFixture();
	$service = new PostService();
	$posts   = new Posts();

	$first = $service->create( PostWriteData::createFromFields( array( 'post_title' => 'Hello World!' ) ) );
	assertSame( 'hello-world', $posts->get( $first )['post_name'] );

	$second = $service->create( PostWriteData::createFromFields( array( 'post_title' => 'Hello World!' ) ) );
	assertSame( 'hello-world-2', $posts->get( $second )['post_name'] );

	$chinese = $service->create( PostWriteData::createFromFields( array( 'post_title' => '中文 标题' ) ) );
	assertSame( '中文-标题', $posts->get( $chinese )['post_name'] );

	$service->update( $first, PostWriteData::createFromFields( array( 'post_name' => 'Custom Name' ) ) );
	assertSame( 'custom-name', $posts->get( $first )['post_name'] );

	$empty = $service->create(
		PostWriteData::createFromFields(
			array(
				'post_title' => 'Empty Slug',
				'post_name'  => '',
			)
		)
	);
	assertTrue( $posts->get( $empty )['post_name'] !== '' );
} );

test( 'TermService 按名称解析时先按 slug 后按名称复用，缺失才新建', function (): void {
	serviceFixture();
	$service = new TermService();

	$created = $service->resolveOrCreate( array( 'taxonomy' => 'post_tag', 'name' => 'News' ) );
	assertSame( $created, $service->resolveOrCreate( array( 'taxonomy' => 'post_tag', 'name' => 'News' ) ) );
	assertSame( $created, $service->resolveOrCreate( array( 'taxonomy' => 'post_tag', 'name' => 'news' ) ), '大小写不同按 slug 命中同一项' );
	assertSame( 1, ( new TermTaxonomy() )->count() );

	$other = $service->resolveOrCreate( array( 'taxonomy' => 'post_tag', 'name' => 'Music' ) );
	assertTrue( $other > $created );
	assertSame( 2, ( new TermTaxonomy() )->count() );

	assertServiceError( 'unknown_taxonomy', 400, fn () => $service->resolveOrCreate( array( 'taxonomy' => 'unknown', 'name' => 'X' ) ) );
} );

test( 'TermService 清洗并唯一化 slug', function (): void {
	serviceFixture();
	$service = new TermService();
	$terms   = new Terms();

	$first     = $service->create( array( 'taxonomy' => 'category', 'name' => 'News Flash' ) );
	$firstTerm = (int) ( new TermTaxonomy() )->get( $first )['term_id'];
	assertSame( 'news-flash', $terms->get( $firstTerm )['slug'] );

	$second     = $service->create( array( 'taxonomy' => 'category', 'name' => 'Other', 'slug' => 'News Flash!' ) );
	$secondTerm = (int) ( new TermTaxonomy() )->get( $second )['term_id'];
	assertSame( 'news-flash-2', $terms->get( $secondTerm )['slug'] );

	$service->update( $second, array( 'slug' => 'Latest News' ) );
	assertSame( 'latest-news', $terms->get( $secondTerm )['slug'] );
} );

test( '文章关联变更后 term_taxonomy.count 同步刷新', function (): void {
	serviceFixture();
	$service        = new PostService();
	$termTaxonomies = new TermTaxonomy();
	$termService    = new TermService();

	$firstTerm  = $termService->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );
	$secondTerm = $termService->create( array( 'taxonomy' => 'category', 'name' => 'Tips' ) );

	$postId = $service->create(
		PostWriteData::createFromFields(
			array(
				'post_title'        => 'Post',
				'term_ids'          => array( $firstTerm ),
			)
		)
	);
	assertSame( 1, $termTaxonomies->get( $firstTerm )['count'] );

	$service->update( $postId, PostWriteData::createFromFields( array( 'term_ids' => array( $secondTerm ) ) ) );
	assertSame( 0, $termTaxonomies->get( $firstTerm )['count'] );
	assertSame( 1, $termTaxonomies->get( $secondTerm )['count'] );

	$service->delete( $postId );
	assertSame( 0, $termTaxonomies->get( $secondTerm )['count'] );
} );

test( 'UserService 忽略角色与等级等特权 meta key', function (): void {
	serviceFixture();
	$users = new Users();
	$users->insert( array( 'ID' => 8, 'user_login' => 'member' ) );
	$meta = new UserMeta();
	$meta->setWndMeta( 8, 'avatar', 12 );

	$service = new UserService();
	$service->update(
		8,
		array(
			'meta' => array(
				'wp_capabilities' => array( 'administrator' => true ),
				'wp_user_level'   => 10,
				'wnd_meta'        => array( 'description' => 'Injected bio' ),
				'locale'          => 'en_US',
			),
		)
	);

	assertSame( null, $meta->getValue( 8, 'wp_capabilities' ) );
	assertSame( null, $meta->getValue( 8, 'wp_user_level' ) );
	assertSame( array( 'avatar' => 12 ), $meta->getValue( 8, 'wnd_meta' ) );
	assertSame( 'en_US', $meta->getValue( 8, 'locale' ) );
} );

test( 'UserService 非法角色在写库前拒绝，create 不留裸用户、update 不改动主表', function (): void {
	serviceFixture();
	$service = new UserService();
	$users   = new Users();
	$meta    = new UserMeta();

	assertThrows(
		ServiceException::class,
		static fn () => $service->create( array( 'user_login' => 'ghost', 'password' => 'pass12345', 'role' => 'subscriber' ) )
	);
	assertSame( null, $users->getByLogin( 'ghost' ) );

	$userId = $service->create( array( 'user_login' => 'member', 'password' => 'pass12345', 'role' => 'editor' ) );
	assertSame( array( 'editor' => true ), $meta->getValue( $userId, 'wp_capabilities' ) );
	assertSame( '7', $meta->getValue( $userId, 'wp_user_level' ) );

	assertThrows(
		ServiceException::class,
		static fn () => $service->update( $userId, array( 'display_name' => 'Hacked', 'role' => 'subscriber' ) )
	);
	assertSame( 'member', $users->get( $userId )['display_name'] );
	assertSame( array( 'editor' => true ), $meta->getValue( $userId, 'wp_capabilities' ) );
} );

test( 'UserService 未传 role 时按 default_role 写入默认角色，update 不传 role 不动角色', function (): void {
	$cases = array(
		array( null, 'author', 2 ),
		array( 'editor', 'editor', 7 ),
		array( 'administrator', 'administrator', 10 ),
		array( 'subscriber', 'author', 2 ),
		array( 'ghost', 'author', 2 ),
	);

	foreach ( $cases as $index => $case ) {
		serviceFixture();
		if ( $case[0] !== null ) {
			update_option( 'default_role', $case[0] );
			SiteOptions::reset();
		}

		$service = new UserService();
		$userId  = $service->create( array( 'user_login' => 'new-' . $index, 'password' => 'pass12345' ) );
		$meta    = new UserMeta();
		assertSame( array( $case[1] => true ), $meta->getValue( $userId, 'wp_capabilities' ) );
		assertSame( (string) $case[2], $meta->getValue( $userId, 'wp_user_level' ) );

		$service->update( $userId, array( 'display_name' => 'Renamed' ) );
		assertSame( array( $case[1] => true ), $meta->getValue( $userId, 'wp_capabilities' ) );
		assertSame( (string) $case[2], $meta->getValue( $userId, 'wp_user_level' ) );
	}
} );

test( 'PostService 新建与更新填充日期字段', function (): void {
	serviceFixture();
	$service = new PostService();
	$posts   = new Posts();

	$postId = $service->create( PostWriteData::createFromFields( array( 'post_title' => 'Dated' ) ) );
	$post   = $posts->get( $postId );
	assertSame( 19, strlen( $post['post_date'] ) );
	assertSame( 19, strlen( $post['post_date_gmt'] ) );
	assertSame( $post['post_date'], $post['post_modified'] );

	$service->update( $postId, PostWriteData::createFromFields( array( 'post_title' => 'Updated' ) ) );
	$updated = $posts->get( $postId );
	assertSame( $post['post_date'], $updated['post_date'] );
	assertSame( 19, strlen( $updated['post_modified'] ) );
	assertSame( 19, strlen( $updated['post_modified_gmt'] ) );
} );

test( 'UserService 新建用户校验登录名、哈希密码并写入 meta', function (): void {
	serviceFixture();
	$service = new UserService();
	$users   = new Users();

	$userId = $service->create(
		array(
			'user_login'   => ' alice ',
			'password'     => 'secret',
			'display_name' => ' Alice ',
			'meta'         => array( 'locale' => 'zh_CN' ),
		)
	);
	$user = $users->get( $userId );
	assertSame( 'alice', $user['user_login'] );
	assertSame( 'Alice', $user['display_name'] );
	assertSame( 19, strlen( $user['user_registered'] ) );
	assertTrue( PasswordHash::verifyPassword( 'secret', $user['user_pass'] ) );
	assertSame( 'zh_CN', ( new UserMeta() )->getValue( $userId, 'locale' ) );

	assertThrows(
		ServiceException::class,
		static fn () => $service->create( array( 'user_login' => 'alice', 'password' => 'pass12345' ) )
	);
} );

test( 'UserService 新建用户时校验邮箱：空放行，非法与已占用拒绝', function (): void {
	serviceFixture();
	$service = new UserService();
	$users   = new Users();

	$users->insert( array( 'ID' => 20, 'user_login' => 'owner', 'user_email' => 'taken@example.com' ) );

	$emptyId = $service->create( array( 'user_login' => 'empty', 'password' => 'pass12345', 'user_email' => '' ) );
	assertSame( '', $users->get( $emptyId )['user_email'] );

	$validId = $service->create( array( 'user_login' => 'fresh', 'password' => 'pass12345', 'user_email' => 'fresh@example.com' ) );
	assertSame( 'fresh@example.com', $users->get( $validId )['user_email'] );

	assertThrows(
		ServiceException::class,
		static fn () => $service->create( array( 'user_login' => 'invalid', 'password' => 'pass12345', 'user_email' => 'not-an-email' ) )
	);
	assertThrows(
		ServiceException::class,
		static fn () => $service->create( array( 'user_login' => 'occupied', 'password' => 'pass12345', 'user_email' => 'taken@example.com' ) )
	);
} );

test( 'PostService 的 terms 分组只保留归属该分类法的 ID', function (): void {
	serviceFixture();
	$service     = new PostService();
	$termService = new TermService();

	$categoryId = $termService->create( array( 'taxonomy' => 'category', 'name' => 'News' ) );
	$tagId      = $termService->create( array( 'taxonomy' => 'post_tag', 'name' => 'Featured' ) );

	$postId = $service->create(
		PostWriteData::createFromFields(
			array(
				'post_title' => 'Post',
				'terms'      => array( 'category' => array( $categoryId, $tagId ) ),
			)
		)
	);
	$relations = ( new TermRelationships() )->select( array( 'object_id' => $postId ) );
	$ids       = array_map( static fn ( array $row ): int => (int) $row['term_taxonomy_id'], $relations );
	assertSame( array( $categoryId ), $ids );
} );

test( 'TermService 创建与更新支持 parent 与 description，并校验父级与层级环', function (): void {
	serviceFixture();
	$service        = new TermService();
	$termTaxonomies = new TermTaxonomy();

	$parentA        = $termTaxonomies->get( $service->create( array( 'taxonomy' => 'category', 'name' => 'Parent A' ) ) );
	$parentB        = $termTaxonomies->get( $service->create( array( 'taxonomy' => 'category', 'name' => 'Parent B' ) ) );
	$parentAId      = (int) $parentA['term_id'];
	$parentBId      = (int) $parentB['term_id'];

	assertServiceError( 'parent_not_found', 400, fn () => $service->create( array( 'taxonomy' => 'category', 'name' => 'Bad', 'parent' => 999 ) ) );
	assertServiceError( 'parent_not_allowed', 400, fn () => $service->create( array( 'taxonomy' => 'post_tag', 'name' => 'Bad Tag', 'parent' => $parentAId ) ) );
	assertServiceError( 'validation_failed', 422, fn () => $service->create( array( 'taxonomy' => 'category', 'name' => 'Bad', 'parent' => -1 ) ), array( 'parent' ) );

	$id = $service->create(
		array(
			'taxonomy'    => 'category',
			'name'        => 'Child',
			'parent'      => (string) $parentAId,
			'description' => ' Desc ',
		)
	);
	$relation = $termTaxonomies->get( $id );
	assertSame( $parentAId, $relation['parent'] );
	assertSame( 'Desc', $relation['description'] );

	assertServiceError( 'parent_cycle', 400, fn () => $service->update( $id, array( 'parent' => (int) $relation['term_id'] ) ) );

	$service->update( $id, array( 'parent' => $parentBId, 'description' => ' New ' ) );
	$updated = $termTaxonomies->get( $id );
	assertSame( $parentBId, $updated['parent'] );
	assertSame( 'New', $updated['description'] );

	// 子项挂在 Parent B 下时，把 Parent B 设为该子项的后代形成环须被拒绝。
	assertServiceError( 'parent_cycle', 400, fn () => $service->update( $parentBId, array( 'parent' => (int) $relation['term_id'] ) ) );

	// 删除父项时，子项 parent 上移一级，对齐 wp_delete_term。
	$service->delete( $parentB['term_taxonomy_id'] );
	assertSame( $parentB['parent'], $termTaxonomies->get( $id )['parent'] );
} );

test( 'TermService 校验名称非空与列宽、拦截同层级重名并约束 slug 唯一化', function (): void {
	serviceFixture();
	$service        = new TermService();
	$termTaxonomies = new TermTaxonomy();
	$terms          = new Terms();

	$parentA = (int) $termTaxonomies->get( $service->create( array( 'taxonomy' => 'category', 'name' => 'Parent A' ) ) )['term_id'];
	$parentB = (int) $termTaxonomies->get( $service->create( array( 'taxonomy' => 'category', 'name' => 'Parent B' ) ) )['term_id'];
	$firstId = $service->create( array( 'taxonomy' => 'category', 'name' => 'News', 'parent' => $parentA ) );

	// 同父级同名拒绝，大小写不同也算重名；换父级或显式给未被占用的 slug 才允许并存。
	assertServiceError( 'term_exists', 422, fn () => $service->create( array( 'taxonomy' => 'category', 'name' => 'News', 'parent' => $parentA ) ), array( 'name' ) );
	assertServiceError( 'term_exists', 422, fn () => $service->create( array( 'taxonomy' => 'category', 'name' => 'news', 'parent' => $parentA ) ), array( 'name' ) );
	assertServiceError( 'term_exists', 422, fn () => $service->create( array( 'taxonomy' => 'category', 'name' => 'News', 'parent' => $parentA, 'slug' => 'news' ) ), array( 'name' ) );
	$siblingId = $service->create( array( 'taxonomy' => 'category', 'name' => 'News', 'parent' => $parentB ) );
	assertTrue( $siblingId > 0, '不同父级允许同名' );
	$distinctSlugId = $service->create( array( 'taxonomy' => 'category', 'name' => 'News', 'parent' => $parentA, 'slug' => 'news-extra' ) );
	assertSame( 'news-extra', (string) $terms->get( (int) $termTaxonomies->get( $distinctSlugId )['term_id'] )['slug'] );

	// 名称必填且不超过列宽，新建与更新同样校验。
	assertServiceError( 'validation_failed', 422, fn () => $service->create( array( 'taxonomy' => 'category', 'name' => '   ' ) ), array( 'name' ) );
	assertServiceError( 'validation_failed', 422, fn () => $service->create( array( 'taxonomy' => 'category', 'name' => str_repeat( 'a', 201 ) ) ), array( 'name' ) );
	assertServiceError( 'validation_failed', 422, fn () => $service->update( $firstId, array( 'name' => ' ' ) ), array( 'name' ) );
	assertServiceError( 'validation_failed', 422, fn () => $service->update( $firstId, array( 'name' => str_repeat( 'a', 201 ) ) ), array( 'name' ) );

	// 清洗不出 slug 时回落为 term_id；超长 slug 按列宽截断，撞车追加后缀也留在 200 字符内。
	$fallbackId  = $service->create( array( 'taxonomy' => 'post_tag', 'name' => '!!!' ) );
	$fallbackRow = $termTaxonomies->get( $fallbackId );
	assertSame( (string) $fallbackRow['term_id'], (string) $terms->get( (int) $fallbackRow['term_id'] )['slug'] );

	$longSlug = str_repeat( 'a', 210 );
	$longId   = $service->create( array( 'taxonomy' => 'post_tag', 'name' => 'Long', 'slug' => $longSlug ) );
	assertSame( 200, strlen( (string) $terms->get( (int) $termTaxonomies->get( $longId )['term_id'] )['slug'] ) );

	$dupSlugId  = $service->create( array( 'taxonomy' => 'post_tag', 'name' => 'Long Two', 'slug' => $longSlug ) );
	$dupSlugRow = $terms->get( (int) $termTaxonomies->get( $dupSlugId )['term_id'] );
	assertSame( 200, strlen( (string) $dupSlugRow['slug'] ) );
	assertTrue( str_ends_with( (string) $dupSlugRow['slug'], '-2' ) );

	// 更新显式 slug 撞到其它项直接拒绝；改回自身 slug 放行，不因同名误伤。
	assertServiceError( 'duplicate_term_slug', 422, fn () => $service->update( $siblingId, array( 'slug' => 'news' ) ), array( 'slug' ) );
	assertServiceError( 'validation_failed', 422, fn () => $service->update( $firstId, array( 'slug' => '!!!' ) ), array( 'slug' ) );
	assertSame( 'news-extra', (string) $terms->get( (int) $termTaxonomies->get( $distinctSlugId )['term_id'] )['slug'] );
	$service->update( $firstId, array( 'slug' => 'news' ) );
	assertSame( 'news', (string) $terms->get( (int) $termTaxonomies->get( $firstId )['term_id'] )['slug'] );
} );

test( 'TermService 更新改名与换父时校验同父级重名，排除自身', function (): void {
	serviceFixture();
	$service        = new TermService();
	$termTaxonomies = new TermTaxonomy();
	$terms          = new Terms();

	$parentA = (int) $termTaxonomies->get( $service->create( array( 'taxonomy' => 'category', 'name' => 'Parent A' ) ) )['term_id'];
	$parentB = (int) $termTaxonomies->get( $service->create( array( 'taxonomy' => 'category', 'name' => 'Parent B' ) ) )['term_id'];
	$musicId = $service->create( array( 'taxonomy' => 'category', 'name' => 'Music', 'parent' => $parentA ) );
	$jazzId  = $service->create( array( 'taxonomy' => 'category', 'name' => 'Jazz', 'parent' => $parentA ) );
	$service->create( array( 'taxonomy' => 'category', 'name' => 'Music', 'parent' => $parentB ) );

	// 改名为同父级已有名称（大小写不同也算重名），即使同时回传独立 slug 也拒绝。
	assertServiceError( 'term_exists', 422, fn () => $service->update( $jazzId, array( 'name' => 'music', 'slug' => 'jazz' ) ), array( 'name' ) );
	assertSame( 'Jazz', (string) $terms->get( (int) $termTaxonomies->get( $jazzId )['term_id'] )['name'] );

	// 只改自身名称大小写不当作与己重名，且不重算 slug。
	$service->update( $musicId, array( 'name' => 'MUSIC' ) );
	$musicRow = $terms->get( (int) $termTaxonomies->get( $musicId )['term_id'] );
	assertSame( 'MUSIC', (string) $musicRow['name'] );
	assertSame( 'music', (string) $musicRow['slug'], '只改名称时 slug 保持原值' );

	// 换父到已有同名项的父级下同样拒绝。
	assertServiceError( 'term_exists', 422, fn () => $service->update( $musicId, array( 'parent' => $parentB ) ), array( 'name' ) );

	// 换父后无同名项则放行；只传 parent 时按当前名称比较。
	$service->update( $jazzId, array( 'parent' => $parentB ) );
	assertSame( $parentB, (int) $termTaxonomies->get( $jazzId )['parent'] );
} );

test( 'TermService getTerm 读回 term_id 与最终 slug，目标行已删时回落空值', function (): void {
	serviceFixture();
	$service        = new TermService();
	$termTaxonomies = new TermTaxonomy();

	$termTaxonomyId = $service->create( array( 'taxonomy' => 'post_tag', 'name' => 'Read Back' ) );
	$termId         = (int) $termTaxonomies->get( $termTaxonomyId )['term_id'];

	$read = $service->getTerm( $termTaxonomyId );
	assertSame( $termId, $read['term_id'] );
	assertSame( $termTaxonomyId, $read['term_taxonomy_id'] );
	assertSame( 'read-back', $read['slug'] );

	// 记录已被删除时仍返回固定形状，调用方拿到 0 与空串而不报错。
	$service->delete( $termTaxonomyId );
	assertSame(
		array(
			'term_id'          => 0,
			'term_taxonomy_id' => $termTaxonomyId,
			'slug'             => '',
		),
		$service->getTerm( $termTaxonomyId )
	);
} );

test( 'TermService 插入后发现更早的同 slug 项时删掉本次两行并复用旧项', function (): void {
	$wpdb = serviceFixture();

	// 在本次 term 落库前写入一条 term_id 更小的同 slug 项，模拟并发事务已先提交、
	// 前置查重看不到而插入后才可见的场景。
	$injectOlder = static function () use ( $wpdb ): void {
		$medoo = $wpdb->medoo();
		$medoo->insert( 'terms', array( 'term_id' => 1, 'name' => 'Race', 'slug' => 'race' ) );
		$medoo->insert(
			'term_taxonomy',
			array(
				'term_taxonomy_id' => 1,
				'term_id'          => 1,
				'taxonomy'         => 'category',
				'description'      => '',
				'parent'           => 0,
				'count'            => 0,
			)
		);
	};
	add_action( 'wkr_before_term_insert', $injectOlder );
	try {
		$returned = ( new TermService() )->create( array( 'taxonomy' => 'category', 'name' => 'Race' ) );
	} finally {
		remove_action( 'wkr_before_term_insert', $injectOlder );
	}

	assertSame( 1, $returned, '命中旧项时返回旧项的 term_taxonomy_id' );
	assertSame( 1, ( new Terms() )->count(), '本次写入的 term 行已删除' );
	assertSame( 1, ( new TermTaxonomy() )->count(), '本次写入的关联行已删除' );
} );

test( 'TermService resolveOrCreate 并发写入同 slug 时复用更早的项', function (): void {
	$wpdb = serviceFixture();
	$injectOlder = static function () use ( $wpdb ): void {
		$medoo = $wpdb->medoo();
		$medoo->insert( 'terms', array( 'term_id' => 1, 'name' => 'Race Tag', 'slug' => 'race-tag' ) );
		$medoo->insert(
			'term_taxonomy',
			array(
				'term_taxonomy_id' => 1,
				'term_id'          => 1,
				'taxonomy'         => 'post_tag',
				'description'      => '',
				'parent'           => 0,
				'count'            => 0,
			)
		);
	};
	add_action( 'wkr_before_term_insert', $injectOlder );
	try {
		$returned = ( new TermService() )->resolveOrCreate( array( 'taxonomy' => 'post_tag', 'name' => 'Race Tag' ) );
	} finally {
		remove_action( 'wkr_before_term_insert', $injectOlder );
	}

	assertSame( 1, $returned, '并发写入命中旧项时返回旧项 ID' );
	assertSame( 1, ( new Terms() )->count() );
	assertSame( 1, ( new TermTaxonomy() )->count() );
} );

test( 'TermService 更新 slug 时写后出现同 slug 其他项则拒绝并回滚', function (): void {
	$wpdb    = serviceFixture();
	$service = new TermService();
	$service->create( array( 'taxonomy' => 'category', 'name' => 'Alpha', 'slug' => 'alpha' ) );
	$secondId     = $service->create( array( 'taxonomy' => 'category', 'name' => 'Beta', 'slug' => 'beta' ) );
	$secondTermId = (int) ( new TermTaxonomy() )->get( $secondId )['term_id'];

	// 在 Beta 的 terms 行写入前插入一条同 slug 项，模拟并发事务已提交、前置查重看不到而写后可见的场景。
	$injectOther = static function () use ( $wpdb ): void {
		$medoo = $wpdb->medoo();
		$medoo->insert( 'terms', array( 'term_id' => 99, 'name' => 'Gamma Other', 'slug' => 'gamma' ) );
		$medoo->insert(
			'term_taxonomy',
			array(
				'term_taxonomy_id' => 99,
				'term_id'          => 99,
				'taxonomy'         => 'category',
				'description'      => '',
				'parent'           => 0,
				'count'            => 0,
			)
		);
	};
	add_action( 'wkr_before_term_update', $injectOther );
	try {
		assertServiceError( 'duplicate_term_slug', 422, fn () => $service->update( $secondId, array( 'slug' => 'gamma' ) ), array( 'slug' ) );
	} finally {
		remove_action( 'wkr_before_term_update', $injectOther );
	}

	assertSame( 'beta', (string) ( new Terms() )->get( $secondTermId )['slug'], '写后命中其他项时本次改 slug 回滚，保持原值' );
} );

test( 'SocialLogin 经 UserService 建用户并写齐角色与头像', function (): void {
	serviceFixture();

	$userId = SocialLogin::login(
		'google',
		array(
			'open_id'      => 'g-123',
			'display_name' => 'Alice',
			'avatar_url'   => 'https://example.com/a.png',
			'email'        => 'alice@example.com',
		)
	);
	$user = ( new Users() )->get( $userId );
	assertSame( $user['user_login'], $user['user_nicename'] );
	assertSame( 'Alice', $user['display_name'] );
	assertSame( 'alice@example.com', $user['user_email'] );
	assertSame( 19, strlen( $user['user_registered'] ) );
	assertTrue( str_starts_with( $user['user_pass'], '$wp$' ) );

	$meta = new UserMeta();
	assertSame( array( 'author' => true ), $meta->getValue( $userId, 'wp_capabilities' ) );
	assertSame( '2', $meta->getValue( $userId, 'wp_user_level' ) );
	assertSame( 'Alice', $meta->getValue( $userId, 'nickname' ) );
	assertSame( 'https://example.com/a.png', $meta->getWndMeta( $userId, 'avatar_url' ) );
	assertSame( $userId, (int) ( new WndAuths() )->find( array( 'type' => 'google', 'identifier' => 'g-123' ) )['user_id'] );

	assertSame( $userId, SocialLogin::login( 'google', array( 'open_id' => 'g-123' ) ) );
	assertSame( 1, ( new Users() )->count() );
} );

test( 'SocialLogin 拒绝已封禁绑定用户登录，避免第三方入口绕过封禁', function (): void {
	serviceFixture();

	$userId = SocialLogin::login( 'google', array( 'open_id' => 'g-ban' ) );
	( new Users() )->update( array( 'user_status' => 1 ), array( 'ID' => $userId ) );

	try {
		SocialLogin::login( 'google', array( 'open_id' => 'g-ban' ) );
		assertTrue( false, '封禁用户应抛 403' );
	} catch ( HttpException $e ) {
		assertSame( 403, $e->status );
		assertSame( 'user_banned', $e->errorCode );
	}
} );

test( 'SocialLogin 按 default_role 设定新建用户角色与等级', function (): void {
	$cases = array(
		array( null, 'author', 2 ),
		array( 'editor', 'editor', 7 ),
		array( 'administrator', 'administrator', 10 ),
		array( 'subscriber', 'author', 2 ),
		array( 'ghost', 'author', 2 ),
	);

	foreach ( $cases as $index => $case ) {
		serviceFixture();
		if ( $case[0] !== null ) {
			update_option( 'default_role', $case[0] );
			SiteOptions::reset();
		}

		$userId = SocialLogin::login( 'google', array( 'open_id' => 'g-role-' . $index ) );
		$meta   = new UserMeta();
		assertSame( array( $case[1] => true ), $meta->getValue( $userId, 'wp_capabilities' ) );
		assertSame( (string) $case[2], $meta->getValue( $userId, 'wp_user_level' ) );
	}
} );

test( 'SocialLogin 邮箱被占用时拒绝创建新用户与绑定', function (): void {
	serviceFixture();
	( new Users() )->insert( array( 'ID' => 30, 'user_login' => 'owner', 'user_email' => 'taken@example.com' ) );

	assertThrows(
		ServiceException::class,
		static fn () => SocialLogin::login(
			'google',
			array(
				'open_id' => 'g-99',
				'email'   => 'taken@example.com',
			)
		)
	);
	assertSame( 1, ( new Users() )->count() );
	assertSame( null, ( new WndAuths() )->find( array( 'type' => 'google', 'identifier' => 'g-99' ) ) );
} );

test( 'SocialLogin 邮箱格式非法时拒绝创建新用户', function (): void {
	serviceFixture();

	assertThrows(
		ServiceException::class,
		static fn () => SocialLogin::login(
			'google',
			array(
				'open_id' => 'g-98',
				'email'   => 'not-an-email',
			)
		)
	);
	assertSame( 0, ( new Users() )->count() );
} );
