<?php
declare( strict_types=1 );

use App\DB\Row;
use App\DB\Rows;
use App\DB\Table\WndAnalyses;
use App\DB\Table\WndAttachments;
use App\DB\Table\WndAuths;
use App\DB\Table\CommentMeta;
use App\DB\Table\Comments;
use App\DB\Table\Links;
use App\DB\Table\WndMails;
use App\DB\Table\Options;
use App\DB\Table\PostMeta;
use App\DB\Table\Posts;
use App\DB\Table\TermMeta;
use App\DB\Table\TermRelationships;
use App\DB\Table\TermTaxonomy;
use App\DB\Table\Terms;
use App\DB\Table\WndTransactions;
use App\DB\Table\UserMeta;
use App\DB\Table\Users;
use App\DB\Table\WndTerms;
use App\DB\Table\WndUsers;
use App\Schema\DatabaseSchema;

/**
 * 表子类完整性：DatabaseSchema 声明的每张表都要有 Row 子类，表名与主键按 DDL，
 * 唯一键按插件缓存字段（决定请求内查询能否缓存），必填列按插件 required_columns
 * 核对，防止漏定义或配置漂移。用反射读默认值，避免实例化 Row 子类时依赖数据库连接。
 */

/** @return array<string, class-string<Row>> 表名到 Row 子类的映射 */
function tableRowClasses(): array {
	return array(
		'posts'              => Posts::class,
		'postmeta'           => PostMeta::class,
		'comments'           => Comments::class,
		'commentmeta'        => CommentMeta::class,
		'links'              => Links::class,
		'options'            => Options::class,
		'terms'              => Terms::class,
		'termmeta'           => TermMeta::class,
		'term_taxonomy'      => TermTaxonomy::class,
		'term_relationships' => TermRelationships::class,
		'users'              => Users::class,
		'usermeta'           => UserMeta::class,
		'wnd_auths'          => WndAuths::class,
		'wnd_terms'          => WndTerms::class,
		'wnd_users'          => WndUsers::class,
		'wnd_transactions'   => WndTransactions::class,
		'wnd_mails'          => WndMails::class,
		'wnd_analyses'       => WndAnalyses::class,
		'wnd_attachments'    => WndAttachments::class,
	);
}

/**
 * 表类默认属性：Row 基础声明叠加子类覆写，Rows 子类组合 Row 时同样适用。
 * @param class-string $class Row 或 Rows 子类
 * @return array<string, mixed> 默认属性值
 */
function rowDefaults( string $class ): array {
	$defaults = ( new ReflectionClass( Row::class ) )->getDefaultProperties();
	if ( $class !== Row::class ) {
		$defaults = array_merge( $defaults, ( new ReflectionClass( $class ) )->getDefaultProperties() );
	}
	return $defaults;
}

test( 'DatabaseSchema 每张表都有 Row 子类，表名与声明一致', static function (): void {
	$classes = tableRowClasses();

	assertSame( DatabaseSchema::getProperties(), array_keys( $classes ), '映射应覆盖全部声明表且顺序一致' );

	foreach ( $classes as $table => $class ) {
		assertTrue( class_exists( $class ), $table . ' 的子类无法加载' );
		assertTrue(
			is_subclass_of( $class, Row::class ) || is_subclass_of( $class, Rows::class ),
			$table . ' 的子类未继承 Row 或 Rows'
		);
		assertSame( $table, rowDefaults( $class )['table'], $table . ' 子类表名不一致' );
	}
} );

test( '表子类主键与 DDL 主键一致', static function (): void {
	$expected = array(
		'posts'              => 'ID',
		'postmeta'           => 'meta_id',
		'comments'           => 'comment_ID',
		'commentmeta'        => 'meta_id',
		'links'              => 'link_id',
		'options'            => 'option_id',
		'terms'              => 'term_id',
		'termmeta'           => 'meta_id',
		'term_taxonomy'      => 'term_taxonomy_id',
		'term_relationships' => '',
		'users'              => 'ID',
		'usermeta'           => 'umeta_id',
		'wnd_auths'          => 'ID',
		'wnd_terms'          => 'ID',
		'wnd_users'          => 'ID',
		'wnd_transactions'   => 'ID',
		'wnd_mails'          => 'ID',
		'wnd_analyses'       => 'ID',
		'wnd_attachments'    => 'ID',
	);

	$classes = tableRowClasses();
	foreach ( $expected as $table => $primaryKey ) {
		assertSame( $primaryKey, rowDefaults( $classes[ $table ] )['primaryKey'], $table . ' 主键不一致' );
	}
} );

test( '表子类只声明可安全行级缓存的身份字段', static function (): void {
	// uniqueKeys 决定等值查询能否作为单行请求内缓存身份：
	// 只声明能稳定定位一行、且写入后可正确清除缓存的字段组合。
	// 普通索引、可多行字段及 meta 的 (对象ID, meta_key) 均不声明。
	$expected = array(
		'posts'              => array( array( 'post_type', 'post_name' ) ),
		'postmeta'           => array(),
		'comments'           => array(),
		'commentmeta'        => array(),
		'links'              => array(),
		'options'            => array( 'option_name' ),
		'terms'              => array(),
		'termmeta'           => array(),
		'term_taxonomy'      => array( array( 'term_id', 'taxonomy' ) ),
		'term_relationships' => array( array( 'object_id', 'term_taxonomy_id' ) ),
		'users'              => array( 'user_login', 'user_email' ),
		'usermeta'           => array(),
		'wnd_auths'          => array( array( 'type', 'identifier' ) ),
		'wnd_terms'          => array( array( 'cat_id', 'tag_id' ) ),
		'wnd_users'          => array( 'user_id' ),
		'wnd_transactions'   => array( 'slug' ),
		'wnd_mails'          => array(),
		'wnd_analyses'       => array( 'post_id' ),
		'wnd_attachments'    => array(),
	);

	$classes = tableRowClasses();
	foreach ( $expected as $table => $uniqueKeys ) {
		assertSame( $uniqueKeys, rowDefaults( $classes[ $table ] )['uniqueKeys'], $table . ' 缓存身份不一致' );
	}
} );

test( '新增表子类必填列与插件 required_columns 一致', static function (): void {
	// required 是写入一条记录最最基本的信息，不是 DDL 约束清单：
	// wnd 表逐列对齐 wnd-frontend 各 DB 类的 required_columns；meta 子类延续
	// postmeta / usermeta 的对象 ID + meta_key 约定；原生表只留记录主体列。
	$expected = array(
		'comments'         => array( 'comment_post_ID', 'comment_content' ),
		'commentmeta'      => array( 'comment_id', 'meta_key' ),
		'links'            => array( 'link_url' ),
		'termmeta'         => array( 'term_id', 'meta_key' ),
		'wnd_terms'        => array( 'cat_id', 'tag_id', 'tag_taxonomy' ),
		'wnd_users'        => array( 'user_id' ),
		'wnd_transactions' => array( 'user_id', 'type', 'total_amount', 'payment_gateway', 'status', 'subject', 'slug' ),
		'wnd_mails'        => array( 'receiver', 'subject', 'content', 'sent_at' ),
		'wnd_analyses'     => array( 'post_id', 'last_viewed_date' ),
		'wnd_attachments'  => array( 'file_path', 'mime_type' ),
	);

	$classes = tableRowClasses();
	foreach ( $expected as $table => $required ) {
		assertSame( $required, rowDefaults( $classes[ $table ] )['required'], $table . ' 必填列不一致' );
	}
} );

test( '复合主键表与 meta 子类的附加配置正确', static function (): void {
	$classes = tableRowClasses();

	assertFalse( rowDefaults( $classes['term_relationships'] )['autoIncrement'], '复合主键表不应自增' );
	assertSame( 'comment_id', rowDefaults( $classes['commentmeta'] )['idColumn'] );
	assertSame( 'term_id', rowDefaults( $classes['termmeta'] )['idColumn'] );
} );
