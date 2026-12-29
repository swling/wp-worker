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
	// 公开文章对匿名可读，非公开状态由 query() 中的 PostQueryPermission::canReadPost 逐条裁决。
	protected bool $allowAnonymous = true;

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
	 * 解析并校验文章 ID，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，ID 非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$id = $request->getQueryString( 'id' );

		if ( $id === null || $id === '' || ! ctype_digit( $id ) || (int) $id < 1 ) {
			throw HttpException::badRequest( 'invalid_post_id', 'post id 必须为正整数' );
		}

		$this->queryArgs = array( 'id' => (int) $id );
	}

	/**
	 * 读取文章行。
	 * @return array<string, mixed> 文章数据
	 */
	#[\Override]
	protected function query(): array {
		$posts = new Posts();
		$post  = $posts->find( array( 'ID' => (int) $this->queryArgs['id'] ) );

		if ( ! is_array( $post ) || $post === array() ) {
			throw HttpException::notFound( 'post_not_found', 'Post not found' );
		}
		if ( ! PostQueryPermission::canReadPost( $post ) ) {
			throw HttpException::forbidden( 'forbidden', 'Not allowed to read this post' );
		}

		// 精确行缓存只存整行，接口层按白名单裁剪返回字段。
		return array_intersect_key( $post, array_flip( static::COLUMNS ) );
	}
}
