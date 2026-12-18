<?php
declare( strict_types=1 );

use App\Api\Query\PostsQueryParamsParser;
use App\Auth\Auth;
use App\Permission\PostQueryPermission;

/**
 * 文章查询权限：公开状态、本人全部状态与跨作者查询的边界。
 *
 * @param array<string, mixed> $query   查询串参数
 * @param string               $context 查询上下文
 * @return array<string, mixed> 收窄后的查询参数
 */
function scopedQueryArgs( array $query, string $context ): array {
	return PostQueryPermission::applyQueryScope( PostsQueryParamsParser::parse( $query ), $context );
}

test( '公开查询只读公开状态，不限作者', static function (): void {
	Auth::clearCurrentUser();

	assertSame( 'publish', scopedQueryArgs( array(), '' )['post_status'] );
	assertSame( '999', scopedQueryArgs( array( 'author' => '999' ), '' )['author'] );
	assertThrows( InvalidArgumentException::class, static fn () => scopedQueryArgs( array( 'status' => 'draft' ), '' ) );

	$allow = static fn ( array $statuses ): array => array( ...$statuses, 'draft' );
	add_filter( 'wkr_posts_public_statuses', $allow );

	try {
		assertSame( 'draft', scopedQueryArgs( array( 'status' => 'draft' ), '' )['post_status'] );
	} finally {
		remove_filter( 'wkr_posts_public_statuses', $allow );
	}
} );

test( '状态哨兵 any 在权限层按上下文展开为默认状态集合', static function (): void {
	Auth::clearCurrentUser();

	assertSame( 'publish', scopedQueryArgs( array( 'status' => 'any' ), '' )['post_status'] );

	$fixture = permissionFunctionFixture( array( 'editor' ) );
	resolvePermissionIdentity( $fixture[1] );

	assertSame(
		array( 'publish', 'future', 'private', 'pending', 'draft', 'wnd-closed', 'auto-draft' ),
		scopedQueryArgs( array( 'status' => 'any' ), 'admin' )['post_status']
	);
} );

test( '面板查询持有 manage_others 可查任意作者的任意状态', static function (): void {
	$fixture = permissionFunctionFixture( array( 'editor' ) );
	resolvePermissionIdentity( $fixture[1] );

	$parsed = scopedQueryArgs( array( 'status' => 'draft' ), 'admin' );
	assertSame( 'draft', $parsed['post_status'] );
	assertFalse( array_key_exists( 'author', $parsed ) );

	assertSame(
		array( 'publish', 'future', 'private', 'pending', 'draft', 'wnd-closed', 'auto-draft' ),
		scopedQueryArgs( array(), 'admin' )['post_status']
	);
	assertSame( 'trash', scopedQueryArgs( array( 'status' => 'trash' ), 'admin' )['post_status'] );
	assertSame( 'inherit', scopedQueryArgs( array( 'status' => 'inherit' ), 'admin' )['post_status'] );
	assertThrows( InvalidArgumentException::class, static fn () => scopedQueryArgs( array( 'status' => 'bogus' ), 'admin' ) );
} );

test( '面板普通作者可查自己全部状态，作者范围不可由请求指定', static function (): void {
	$fixture = permissionFunctionFixture( array( 'author' ) );
	resolvePermissionIdentity( $fixture[1] );

	$parsed = scopedQueryArgs( array( 'status' => 'draft', 'author' => '999' ), 'admin' );
	assertSame( 'draft', $parsed['post_status'] );
	assertSame( 7, $parsed['author'] );

	assertSame( '999', scopedQueryArgs( array( 'author' => '999' ), '' )['author'] );
} );

test( '面板查询未登录回落到公开白名单', static function (): void {
	permissionFunctionFixture( array( 'author' ) );
	Auth::clearCurrentUser();

	assertSame( 'publish', scopedQueryArgs( array(), 'admin' )['post_status'] );
	assertThrows( InvalidArgumentException::class, static fn () => scopedQueryArgs( array( 'status' => 'draft' ), 'admin' ) );
} );
