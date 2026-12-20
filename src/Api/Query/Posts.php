<?php
declare( strict_types=1 );

namespace App\Api\Query;

use App\Api\QueryApi;
use App\Http\HttpException;
use App\Http\Request;
use App\DB\Query\PostsQuery;
use App\Api\Query\PostsQueryParamsParser;
use App\Permission\PostQueryPermission;
use InvalidArgumentException;
use function wkr_get_attachment_url;
use function wkr_get_permalink;
use function wkr_get_views;

/**
 * GET /api/query/posts
 *
 * 文章列表：查询串经 PostsQueryParamsParser 转成 WP_Query 风格参数，交给 PostsQuery 执行。
 * 与项目列表契约一致，返回 items / has_more / page / per_page；items 每行附带 meta / terms /
 * thumbnail / total_views，并补好 link 与 term id 别名供展示，多取一条判断 has_more。
 */
final class Posts extends QueryApi {
	/** 多行列表查询，显式开启查询缓存。 */
	protected bool $cacheEnabled = true;

	/**
	 * 列表查询依赖的全部表，任一表代际变化即失效缓存。
	 *
	 * 与前端列表不同：本接口的 query() 会 attach meta / term 进结果行，缓存条目含
	 * 这些快照，所以即便本次没用 meta_query / tax_query、关了预热，postmeta 与 term
	 * 三表写入也会让缓存里的快照过期。因此不能按本次参数收窄，必须恒声明这些表。
	 *
	 * wnd_analyses 刻意不列入：浏览量更新频繁，列入会让 posts 列表缓存随之频繁失效，
	 * 而浏览量不是什么特别重要的数据，缓存里的 total_views 短暂滞后可接受，实时值由
	 * 模板 / 接口逐条调 wkr_get_views() 读取。缩略图附件表列入是因为 thumbnail 是列表
	 * 展示的关键字段，不允许滞后。
	 *
	 * @return array<int, string>
	 */
	#[\Override]
	protected function cacheTables(): array {
		return array( 'posts', 'postmeta', 'term_relationships', 'term_taxonomy', 'terms', 'wnd_attachments' );
	}

	/**
	 * 参数转换由 PostsQueryParamsParser 完成，状态（含 any 哨兵）与作者范围由
	 * PostQueryPermission 收窄；非法形态统一转成 400。
	 *
	 * @param Request $request 当前请求
	 * @return void 无返回值，参数非法抛 400
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		try {
			$query   = $request->query();
			$context = (string) ( $query['context'] ?? '' );
			$args    = PostsQueryParamsParser::parse( $query );
			$args    = PostQueryPermission::applyQueryScope( $args, $context );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'invalid_query', $e->getMessage() );
		}

		$this->queryArgs = array(
			'args'     => $args,
			'page'     => $args['paged'],
			'per_page' => $args['posts_per_page'],
		);
	}

	/**
	 * 拼出查询参数并跑完 pre_query，用最终参数作为缓存键与查询的共同输入。
	 *
	 * 显式给 offset，避免多取一条后按放大过的 per_page 计算翻页偏移。
	 *
	 * @param array<string, mixed> $queryArgs API 校验后的输入
	 * @return array<string, mixed> PostsQuery 的最终参数
	 */
	#[\Override]
	protected function resolveQueryArgs( array $queryArgs ): array {
		$args                   = $queryArgs['args'];
		$args['posts_per_page'] = $queryArgs['per_page'] + 1;
		$args['offset']         = ( $queryArgs['page'] - 1 ) * $queryArgs['per_page'];

		try {
			return ( new PostsQuery() )->resolveArgs( $args );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'invalid_query', $e->getMessage() );
		}
	}

	/**
	 * 用 resolveQueryArgs() 给出的最终参数执行一次 PostsQuery。
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query(): array {
		$queryArgs = $this->queryArgs;
		$resolved  = $this->resolvedArgs() ?? $this->resolveQueryArgs( $queryArgs );

		try {
			$query = new PostsQuery();
			$rows  = $query->queryResolved( $resolved );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'invalid_query', $e->getMessage() );
		}

		$hasMore = count( $rows ) > $queryArgs['per_page'];

		if ( $hasMore ) {
			array_pop( $rows );
		}

		// 缩略图 / 浏览量预热已在 PostsQuery::afterQuery() 与 meta / term 一并完成，
		// API 与前端模板查询共用；这里把展示字段一次补进 items 行，不再另出一份 results。
		$rows = $query->attachMetaAndTerms( $rows );
		$rows = static::attachThumbnails( $rows );
		$rows = static::attachViews( $rows );
		$rows = array_map( static::buildListRow(...), $rows );

		return array(
			'items'    => $rows,
			'has_more' => $hasMore,
			'page'     => $queryArgs['page'],
			'per_page' => $queryArgs['per_page'],
		);
	}

	/**
	 * 给结果行补缩略图 URL：从 wnd_meta 的 _thumbnail_id 子键取附件 ID，走全局读取函数。
	 *
	 * wkr_get_attachment_url() 与 PostsQuery 预热共用同一份请求内缓存，逐条读命中、不重复查库；
	 * 附件 ID 缺失或记录不存在时保持空串，前端回退到占位图。
	 *
	 * @param array<int, array<string, mixed>> $rows 已挂 meta / terms 的结果行
	 * @return array<int, array<string, mixed>> 补好 thumbnail 的结果行
	 */
	private static function attachThumbnails( array $rows ): array {
		foreach ( $rows as &$row ) {
			$thumbnailId      = static::readThumbnailId( $row );
			$row['thumbnail'] = $thumbnailId > 0 ? wkr_get_attachment_url( $thumbnailId ) : '';
		}
		unset( $row );

		return $rows;
	}

	/**
	 * 给结果行补浏览量：走全局读取函数，命中 PostsQuery 预热缓存，不重复查库。
	 *
	 * 字段名 total_views 与统计列、排序参数、wkr_get_views() 默认 period 三处一致；
	 * 统计缺行时该函数返回 0，列表不会出现 null。
	 *
	 * @param array<int, array<string, mixed>> $rows 已挂 meta / terms 的结果行
	 * @return array<int, array<string, mixed>> 补好 total_views 的结果行
	 */
	private static function attachViews( array $rows ): array {
		foreach ( $rows as &$row ) {
			$row['total_views'] = wkr_get_views( (int) ( $row['ID'] ?? 0 ) );
		}
		unset( $row );

		return $rows;
	}

	/**
	 * 从结果行的 wnd_meta 读取缩略图附件 ID：值列表取首行，数组取 _thumbnail_id 子键。
	 *
	 * 与插件 wnd_get_post_meta( $id, '_thumbnail_id' ) 同口径：缩略图 ID 存在
	 * wnd_meta 数组的同名子键，不是独立 postmeta 行。非数字按未设置处理。
	 *
	 * @param array<string, mixed> $row 已挂 meta 的结果行
	 * @return int 缩略图附件 ID，0 表示未设置
	 */
	private static function readThumbnailId( array $row ): int {
		$wndMeta = $row['meta']['wnd_meta'][0] ?? null;
		if ( ! is_array( $wndMeta ) ) {
			return 0;
		}

		$thumbnailId = $wndMeta['_thumbnail_id'] ?? 0;

		return is_numeric( $thumbnailId ) ? (int) $thumbnailId : 0;
	}

	/**
	 * 给 items 行补列表展示字段：link 与 term 的 id 别名。
	 * thumbnail / total_views 由 attachThumbnails() / attachViews() 补好，这里不再改写；
	 * terms 保持 taxonomy => term 列表的分组结构，交由模板 flatTerms 展平。
	 *
	 * @param array<string, mixed> $row posts 查询行（已带 meta / terms / thumbnail / total_views）
	 * @return array<string, mixed> 可直接供展示的 items 行
	 */
	private static function buildListRow( array $row ): array {
		$row['link'] = wkr_get_permalink( $row );

		$terms = array();

		foreach ( (array) ( $row['terms'] ?? array() ) as $taxonomy => $items ) {
			foreach ( (array) $items as $term ) {
				if ( is_array( $term ) ) {
					// 项目 term 主键叫 term_id，插件模板用 id 作列表 key，补别名不改原字段。
					$term['id'] = $term['id'] ?? ( $term['term_id'] ?? '' );
					$terms[ $taxonomy ][] = $term;
				}
			}
		}

		$row['terms'] = $terms;

		return $row;
	}
}
