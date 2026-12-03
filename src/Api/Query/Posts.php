<?php
declare( strict_types=1 );

namespace App\Api\Query;

use App\Api\QueryApi;
use App\Http\HttpException;
use App\Http\Request;

/**
 * GET /api/query/posts
 *
 * 文章列表：复数路径表示集合，筛选条件走查询串。
 * 只执行一次 SELECT；多取一条判断 has_more，不统计总数。
 */
final class Posts extends QueryApi {
	/** @var array<int, string> */
	private const COLUMNS = array(
		'ID',
		'post_author',
		'post_date',
		'post_title',
		'post_excerpt',
		'post_status',
		'post_name',
		'post_parent',
		'guid',
		'menu_order',
		'post_type',
		'comment_count',
		'post_modified',
	);

	/** @var array<int, string> */
	private const STATUSES   = array( 'publish', 'draft', 'private', 'pending', 'future' );
	/** @var array<int, string> */
	private const POST_TYPES = array( 'post', 'page' );
	/** @var array<int, string> */
	private const ORDERS     = array( 'ASC', 'DESC' );

	private const DEFAULT_PER_PAGE = 20;
	private const MAX_PER_PAGE     = 100;

	/**
	 * @return array<int, string>
	 */
	#[\Override]
	protected function cacheTables(): array {
		return array( 'posts' );
	}

	// ------------------------------------------------------------------
	// 校验：筛选条件与分页分开，不查数据库
	// ------------------------------------------------------------------

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$filters    = $this->validateFilters( $request );
		$pagination = $this->validatePagination( $request );

		return array_merge( $filters, $pagination );
	}

	/**
	 * 校验筛选类查询参数，非法值直接抛异常。
	 *
	 * @return array<string, mixed>
	 */
	private function validateFilters( Request $request ): array {
		$status = $request->queryString( 'status', 'publish' );

		if ( ! in_array( $status, static::STATUSES, true ) ) {
			throw HttpException::badRequest( 'invalid_status', 'status 不在允许的范围内' );
		}

		$postType = $request->queryString( 'post_type', 'post' );

		if ( ! in_array( $postType, static::POST_TYPES, true ) ) {
			throw HttpException::badRequest( 'invalid_post_type', 'post_type 不在允许的范围内' );
		}

		$order = strtoupper( $request->queryString( 'order', 'DESC' ) );

		if ( ! in_array( $order, static::ORDERS, true ) ) {
			throw HttpException::badRequest( 'invalid_order', 'order 只能是 ASC 或 DESC' );
		}

		$author    = null;
		$rawAuthor = $request->queryString( 'author' );

		if ( $rawAuthor !== null && $rawAuthor !== '' ) {
			if ( ! ctype_digit( $rawAuthor ) || (int) $rawAuthor < 1 ) {
				throw HttpException::badRequest( 'invalid_author', 'author 必须为正整数' );
			}

			$author = (int) $rawAuthor;
		}

		return array(
			'status'    => $status,
			'post_type' => $postType,
			'order'     => $order,
			'author'    => $author,
		);
	}

	/**
	 * 校验分页参数，page 从 1 起，per_page 有硬上限。
	 *
	 * @return array<string, int>
	 */
	private function validatePagination( Request $request ): array {
		$page = $this->parsePositiveInt( $request->queryString( 'page' ), 1 );

		if ( $page === null ) {
			throw HttpException::badRequest( 'invalid_page', 'page 必须为正整数' );
		}

		$perPage = $this->parsePositiveInt( $request->queryString( 'per_page' ), static::DEFAULT_PER_PAGE );

		if ( $perPage === null || $perPage > static::MAX_PER_PAGE ) {
			throw HttpException::badRequest(
				'invalid_per_page',
				'per_page 必须是 1 到 ' . static::MAX_PER_PAGE . ' 之间的整数'
			);
		}

		return array(
			'page'     => $page,
			'per_page' => $perPage,
		);
	}

	/**
	 * 空值取默认值；非空必须是正整数，否则返回 null。
	 */
	private function parsePositiveInt( ?string $value, int $default ): ?int {
		if ( $value === null || $value === '' ) {
			return $default;
		}

		return ctype_digit( $value ) && (int) $value > 0 ? (int) $value : null;
	}

	// ------------------------------------------------------------------
	// 查询：只执行一次 SELECT
	// ------------------------------------------------------------------

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query( array $input ): array {
		$where = array(
			'post_status' => $input['status'],
			'post_type'   => $input['post_type'],
		);

		if ( $input['author'] !== null ) {
			$where['post_author'] = $input['author'];
		}

		// 多取一条判断是否有下一页，避免 count() 带来的额外查询开销。
		$offset   = ( $input['page'] - 1 ) * $input['per_page'];
		$fetch    = $input['per_page'] + 1;

		$where['ORDER'] = array( 'ID' => $input['order'] );
		$where['LIMIT'] = array( $offset, $fetch );

		$rows = $this->database->connection()->select( 'posts', static::COLUMNS, $where );

		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		$hasMore = count( $rows ) > $input['per_page'];

		if ( $hasMore ) {
			array_pop( $rows );
		}

		return array(
			'items'    => $rows,
			'has_more' => $hasMore,
			'page'     => $input['page'],
			'per_page' => $input['per_page'],
		);
	}
}
