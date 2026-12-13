<?php
declare( strict_types=1 );

namespace App\Api\Query;

use App\Api\QueryApi;
use App\DB\Table\Posts;
use App\Http\HttpException;
use App\Http\Request;
use App\Permission\PostQueryPermission;

/**
 * GET /api/query/post?id=1
 *
 * 按 WordPress 文章 ID 读取单条记录，字段限定在 COLUMNS 白名单内；
 * 可见范围由 PostQueryPermission 裁决，记录不存在返回 404，越权返回 403，参数非法返回 400。
 */
final class Post extends QueryApi {
	/** @var array<int, string> */
	private const COLUMNS = array(
		'ID',
		'post_author',
		'post_date',
		'post_date_gmt',
		'post_title',
		'post_content',
		'post_excerpt',
		'post_status',
		'post_name',
		'post_parent',
		'guid',
		'menu_order',
		'post_type',
		'post_mime_type',
		'comment_count',
		'post_modified',
		'post_modified_gmt',
	);

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$id = $request->queryString( 'id' );

		if ( $id === null || $id === '' || ! ctype_digit( $id ) || (int) $id < 1 ) {
			throw HttpException::badRequest( 'invalid_post_id', 'post id 必须为正整数' );
		}

		return array( 'id' => (int) $id );
	}

	/**
	 * @param array<string, mixed> $queryArgs
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query( array $queryArgs ): array {
		$posts = new Posts();
		$post  = $posts->find( array( 'ID' => (int) $queryArgs['id'] ), static::COLUMNS );

		if ( ! is_array( $post ) || $post === array() ) {
			throw HttpException::notFound( 'post_not_found', 'Post not found' );
		}
		if ( ! PostQueryPermission::canReadPost( $post ) ) {
			throw HttpException::forbidden( 'forbidden', 'Not allowed to read this post' );
		}

		return $post;
	}
}
