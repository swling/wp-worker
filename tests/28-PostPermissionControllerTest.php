<?php
declare( strict_types=1 );

namespace App\Theme\Permission {
	use App\Http\HttpException;
	use App\Permission\PostPermissionController;

	/**
	 * 测试用主题 PPC：blocked 类型一律拒绝新建。
	 */
	class PPC_Blocked extends PostPermissionController {
		#[\Override]
		public function checkCreate( array $postFields ): void {
			throw HttpException::forbidden( 'blocked_by_theme', 'Blocked by theme PPC' );
		}
	}
}

namespace {
	use App\Http\HttpException;
	use App\Permission\PostPermissionController;
	use App\Schema\PostTypes;

	test( '默认 PPC 实例按内容类型解析主题子类', function (): void {
		$blocked = PostPermissionController::getInstance( 'blocked' );
		$post    = PostPermissionController::getInstance( 'post' );

		assertTrue( $blocked instanceof \App\Theme\Permission\PPC_Blocked );
		assertFalse( $post instanceof \App\Theme\Permission\PPC_Blocked );
		assertTrue( PostPermissionController::getInstance( '' ) instanceof PostPermissionController );
	} );

	test( 'wkr_ppc_instance 过滤器可替换实例，非法实例按 400 拒绝', function (): void {
		$replace = new class( 'filtered' ) extends PostPermissionController {
		};
		$onFilter = static fn ( PostPermissionController $instance, string $type ): PostPermissionController => $type === 'filtered' ? $replace : $instance;
		add_filter( 'wkr_ppc_instance', $onFilter, 10, 2 );
		try {
			assertTrue( PostPermissionController::getInstance( 'filtered' ) === $replace );
			assertFalse( PostPermissionController::getInstance( 'post' ) === $replace );
		} finally {
			remove_filter( 'wkr_ppc_instance', $onFilter, 10 );
		}

		$invalid = static fn (): object => new \stdClass();
		add_filter( 'wkr_ppc_instance', $invalid );
		try {
			$caught = null;
			try {
				PostPermissionController::getInstance( 'post' );
			} catch ( HttpException $e ) {
				$caught = $e;
			}
			assertTrue( $caught instanceof HttpException );
			assertSame( 400, $caught->status );
			assertSame( 'invalid_ppc_instance', $caught->errorCode );
		} finally {
			remove_filter( 'wkr_ppc_instance', $invalid );
		}
	} );

	test( '一次写请求只解析一次 PPC，匿名门禁不解析实例', function (): void {
		$database = postActionFixture(
			array( 7 => array( 'author' ) ),
			array( array( 'ID' => 101, 'post_title' => 'Mine', 'post_author' => 7, 'post_status' => 'pending', 'post_type' => 'post' ) )
		);
		$types   = array();
		$counter = static function ( PostPermissionController $instance, string $type ) use ( &$types ): PostPermissionController {
			$types[] = $type;

			return $instance;
		};
		add_filter( 'wkr_ppc_instance', $counter, 10, 2 );

		try {
			$created = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'post_title' => 'New' ) ) );
			assertSame( 200, $created['status'] );
			assertSame( array( 'post' ), $types );

			$types   = array();
			$updated = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_excerpt' => 'ok' ) ) );
			assertSame( 200, $updated['status'] );
			assertSame( array( 'post' ), $types );

			$types     = array();
			$anonymous = postAction( $database, '/api/action/post/update-status', null, array( 'post' => array( 'ID' => '101', 'post_status' => 'draft' ) ) );
			assertSame( 401, $anonymous['status'] );
			assertSame( array(), $types );
		} finally {
			remove_filter( 'wkr_ppc_instance', $counter, 10 );
		}
	} );

	test( '写动作类型白名单以声明为准，过滤器只能收窄', function (): void {
		$theme    = wkrTestThemeName( 'ppc_whitelist_test' );
		$previous = $_SERVER['WKR_THEME'] ?? null;

		try {
			tempTheme( $theme, "<?php\nreturn [ 'post_types' => [ 'claim' => [ 'url_identifier' => 'id', 'url_prefix' => 'claim' ] ] ];\n" );
			$_SERVER['WKR_THEME'] = $theme;

			$ppc = PostPermissionController::getInstance( 'post' );
			assertTrue( PostTypes::isWritable( 'claim' ) );
			assertTrue( in_array( 'claim', PostTypes::getWritableNames(), true ) );
			$ppc->guardTypeAllowed( 'claim' );

			$widening = static fn ( array $types ): array => array( 'post', 'page', 'missing' );
			add_filter( 'wkr_allowed_post_types', $widening );
			try {
				$caught = null;
				try {
					$ppc->guardTypeAllowed( 'missing' );
				} catch ( HttpException $e ) {
					$caught = $e;
				}
				assertTrue( $caught instanceof HttpException );
				assertSame( 400, $caught->status );
				assertSame( 'invalid_post_type', $caught->errorCode );
			} finally {
				remove_filter( 'wkr_allowed_post_types', $widening );
			}

			$narrowing = static fn ( array $types ): array => array( 'post' );
			add_filter( 'wkr_allowed_post_types', $narrowing );
			try {
				$caught = null;
				try {
					$ppc->guardTypeAllowed( 'claim' );
				} catch ( HttpException $e ) {
					$caught = $e;
				}
				assertTrue( $caught instanceof HttpException );
				assertSame( 400, $caught->status );
				assertSame( 'invalid_post_type', $caught->errorCode );
			} finally {
				remove_filter( 'wkr_allowed_post_types', $narrowing );
			}
		} finally {
			if ( $previous === null ) {
				unset( $_SERVER['WKR_THEME'] );
			} else {
				$_SERVER['WKR_THEME'] = $previous;
			}
		}
	} );

	test( '主题 PPC 的拒绝在 post/insert 端到端生效', function (): void {
		$database = postActionFixture( array( 7 => array( 'author' ) ) );
		$body     = postAction(
			$database,
			'/api/action/post/insert',
			7,
			array( 'post' => array( 'post_title' => 'Blocked', 'post_type' => 'blocked' ) )
		);

		assertSame( 403, $body['status'] );
		assertSame( 'blocked_by_theme', $body['error']['code'] );
		assertSame( 0, ( new \App\DB\Table\Posts() )->count() );
	} );

	test( 'PPC 原文有副本时拒绝编辑装载并给出副本编辑链接', function (): void {
		$database = postActionFixture(
			array( 7 => array( 'author' ) ),
			array( array( 'ID' => 101, 'post_title' => 'Live', 'post_author' => 7, 'post_status' => 'publish', 'post_type' => 'post' ) )
		);

		$created    = postAction( $database, '/api/action/post/insert', 7, array( 'post' => array( 'ID' => '101', 'post_title' => 'Changed' ) ) );
		$revisionId = (int) $created['data']['ID'];

		$caught = null;
		try {
			PostPermissionController::getInstance( 'post' )->checkPendingRevision( 101 );
		} catch ( HttpException $e ) {
			$caught = $e;
		}

		assertTrue( $caught instanceof HttpException );
		assertSame( 422, $caught->status );
		assertSame( '/dashboard?module=post/post-form&post_id=' . $revisionId, $caught->errors['revision_edit_url'] );
	} );
}
