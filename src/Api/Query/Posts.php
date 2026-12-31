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
use function wkr_get_post_preview_url;

/**
 * GET /api/query/posts
 *
 * 文章列表：查询串经 PostsQueryParamsParser 转成 WP_Query 风格参数，交给 PostsQuery 执行。
 * 与项目列表契约一致，返回 items / has_more / page / per_page；items 每行附带 meta / terms /
 * thumbnail / total_views，并补好 link 与 term id 别名供展示，多取一条判断 has_more。
 */
final class Posts extends QueryApi {
	// 公开文章列表对匿名可读：parseData() 经 PostQueryPermission 收窄状态与作者，输出 meta 也走公开白名单。
	protected bool $allowAnonymous = true;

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
			$query   = $request->getQuery();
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

		// 展示字段由 attachRelatedData() 在同一遍循环内补齐（meta / terms / 缩略图 / 浏览量），
		// 预热已在 PostsQuery::afterQuery() 完成。
		$rows = $query->attachRelatedData( $rows );
		$rows = static::filterPublicMeta( $rows );
		$rows = array_map( static::buildListRow(...), $rows );

		return array(
			'items'    => $rows,
			'has_more' => $hasMore,
			'page'     => $queryArgs['page'],
			'per_page' => $queryArgs['per_page'],
		);
	}

	/**
	 * 按 wkr_posts_public_meta 收窄结果行的 meta，只对外公开白名单内的键。
	 *
	 * 底层 loader 返回全量 meta，缩略图等展示字段要从 wnd_meta 读 ID，故本方法
	 * 在 attach 之后调用：先过滤会在白名单不含 wnd_meta 时丢缩略图。filter 在
	 * 一次调用里只取一份白名单，不逐行触发。
	 *
	 * @param array<int, array<string, mixed>> $rows 已挂 meta 的结果行
	 * @return array<int, array<string, mixed>> meta 已收窄的结果行
	 */
	private static function filterPublicMeta( array $rows ): array {
		$keys  = apply_filters( 'wkr_posts_public_meta', array() );
		$allow = array();
		if ( is_array( $keys ) ) {
			foreach ( $keys as $key ) {
				if ( is_string( $key ) && $key !== '' ) {
					$allow[ $key ] = true;
				}
			}
		}

		foreach ( $rows as &$row ) {
			$row['meta'] = array_intersect_key( $row['meta'] ?? array(), $allow );
		}
		unset( $row );

		return $rows;
	}

	/**
	 * 给 items 行补列表展示字段：link 与 term 的 id 别名。
	 * link 对非公开状态附 ?preview=true，供作者或管理角色在面板点开预览；
	 * thumbnail / total_views 由 wkr_decorate_post_row() 补好，这里不再改写；
	 * terms 保持 taxonomy => term 列表的分组结构，交由模板 flatTerms 展平。
	 *
	 * @param array<string, mixed> $row posts 查询行（已带 meta / terms / thumbnail / total_views）
	 * @return array<string, mixed> 可直接供展示的 items 行
	 */
	private static function buildListRow( array $row ): array {
		$row['link'] = wkr_get_post_preview_url( $row );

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
