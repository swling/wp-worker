<?php
declare( strict_types=1 );

use App\Auth\Token;
use App\Config;
use App\DB\Database;
use App\Http\Request;
use App\Auth\Auth;
use App\Auth\AuthUser;
use App\Auth\CapabilityMap;

/**
 * 权限判断：从 usermeta 读角色到 AuthUser::can 判断的整条链路。
 * 不涉及 API、面板、菜单等业务流程。
 */

test( 'Auth::resolveUser 从 usermeta 读出角色，再按角色判断能力', function (): void {
	$values = fixtureConfig();
	$values['db']['type']     = 'sqlite';
	$values['db']['database'] = ':memory:';

	$config = Config::fromArray( $values );
	Token::configure( $config );
	Auth::configure( $config );

	$database = new Database( $config );
	$medoo    = $database->connection();
	$GLOBALS['wpdb'] = $database->wpdb();
	$medoo->exec( 'CREATE TABLE wp_users ( ID INTEGER PRIMARY KEY, user_status INTEGER DEFAULT 0 )' );
	$medoo->exec( 'CREATE TABLE wp_usermeta ( umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	$medoo->insert( 'users', array( 'ID' => 7 ) );
	$medoo->insert(
		'usermeta',
		array(
			'user_id'    => 7,
			'meta_key'   => 'wp_capabilities',
			'meta_value' => serialize( array( 'author' => true ) ),
		)
	);

	$token = Token::signToken( 7 );
	$backup = $_SERVER;
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
	$_SERVER['REQUEST_METHOD']     = 'GET';
	$_SERVER['REQUEST_URI']        = '/';
	unset( $_COOKIE[ \App\Http\Cookie::TOKEN_NAME ] );

	try {
		$user = Auth::resolveUser( Request::fromGlobals(), $database );

		assertTrue( $user instanceof AuthUser );
		assertSame( 7, $user->id );
		assertSame( array( 'author' ), $user->roles );
		assertTrue( $user->can( 'edit_posts' ) );
		assertFalse( $user->can( 'manage_options' ) );
		assertTrue( $user->can( 'edit_post', 7 ) );
		assertFalse( $user->can( 'edit_post', 8 ) );
	} finally {
		$_SERVER = $backup;
	}
} );

test( '角色能力按角色汇总，未知角色与空角色返回空集合', function (): void {
	assertSame(
		array( 'read' => true, 'edit_posts' => true, 'delete_posts' => true ),
		CapabilityMap::forRoles( array( 'author' ) )
	);
	assertSame( array(), CapabilityMap::forRoles( array( 'unknown_role' ) ) );
	assertSame( array(), CapabilityMap::forRoles( array() ) );

	$author = CapabilityMap::forRoles( array( 'author' ) );
	assertTrue( isset( $author['edit_posts'] ) );
	assertTrue( isset( $author['delete_posts'] ) );
	assertFalse( isset( $author['manage_options'] ) );
	assertFalse( isset( $author['manage_others'] ) );
} );

test( '多角色能力合并，重复能力不重复', function (): void {
	$capabilities = CapabilityMap::forRoles( array( 'author', 'editor' ) );

	assertTrue( isset( $capabilities['read'] ) );
	assertTrue( isset( $capabilities['edit_posts'] ) );
	assertTrue( isset( $capabilities['manage_others'] ) );
	assertTrue( isset( $capabilities['publish_posts'] ) );
	assertSame( 5, count( $capabilities ) );
} );

test( '直接能力判断：未知能力、未知角色返回假', function (): void {
	assertTrue( CapabilityMap::can( array( 'author' ), 'edit_posts' ) );
	assertFalse( CapabilityMap::can( array( 'author' ), 'manage_options' ) );
	assertFalse( CapabilityMap::can( array( 'author' ), 'unknown_capability' ) );
	assertFalse( CapabilityMap::can( array( 'unknown_role' ), 'read' ) );
} );

test( '对象级能力：作者本人与空对象参数只看基础能力', function (): void {
	assertTrue( CapabilityMap::can( array( 'author' ), 'edit_post', 7, 7 ) );
	assertTrue( CapabilityMap::can( array( 'author' ), 'delete_post', 7, 7 ) );
	assertTrue( CapabilityMap::can( array( 'author' ), 'edit_post', null, 7 ) );
	assertFalse( CapabilityMap::can( array( 'unknown_role' ), 'edit_post', 7, 7 ) );
} );

test( '对象级能力：他人内容需要 manage_others', function (): void {
	assertFalse( CapabilityMap::can( array( 'author' ), 'edit_post', 8, 7 ) );
	assertFalse( CapabilityMap::can( array( 'author' ), 'delete_post', 8, 7 ) );
	assertTrue( CapabilityMap::can( array( 'editor' ), 'edit_post', 8, 7 ) );
	assertTrue( CapabilityMap::can( array( 'administrator' ), 'delete_post', 8, 7 ) );
	assertFalse( CapabilityMap::can( array( 'unknown_role' ), 'edit_post', 8, 7 ) );
} );

test( 'AuthUser::can 委托角色映射，并以自身 ID 判断对象归属', function (): void {
	$author = new AuthUser( 7, array( 'author' ) );

	assertTrue( $author->can( 'read' ) );
	assertTrue( $author->can( 'edit_post', 7 ) );
	assertFalse( $author->can( 'edit_post', 8 ) );
	assertFalse( $author->can( 'manage_options' ) );
	assertTrue( $author->hasRole( 'author' ) );
	assertFalse( $author->hasRole( 'administrator' ) );
} );
