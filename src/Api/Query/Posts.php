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
use function wkr_get_permalink;

/**
 * GET /api/query/posts
 *
 * 文章列表：查询串经 PostsQueryParamsParser 转成 WP_Query 风格参数，交给 PostsQuery 执行。
 * items 每行附带 meta / terms；对外仍返回 has_more / page / per_page，多取一条判断 has_more。
 */
final class Posts extends QueryApi {
	/** 多行列表查询，显式开启查询缓存。 */
	protected bool $cacheEnabled = true;

	/**
	 * 列表查询依赖的全部表，任一表代际变化即失效缓存。
	 *
	 * 与前端列表不同：本接口的 query() 会 attach meta / term 进结果行，缓存条目含
	 * 这些快照，所以即便本次没用 meta_query / tax_query、关了预热，postmeta 与 term
	 * 三表写入也会让缓存里的快照过期。因此不能按本次参数收窄，必须恒声明五张表。
	 *
	 * @return array<int, string>
	 */
	#[\Override]
	protected function cacheTables(): array {
		return array( 'posts', 'postmeta', 'term_relationships', 'term_taxonomy', 'terms' );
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

		$rows = $query->attachMetaAndTerms( $rows );

		return array(
			'items'    => $rows,
			'has_more' => $hasMore,
			'page'     => $queryArgs['page'],
			'per_page' => $queryArgs['per_page'],
			// 插件 wnd_posts 同形字段，供照搬的 posts.vue 直接使用；items 契约保持不变。
			'results'  => array_map( static::buildListRow(...), $rows ),
			'number'   => count( $rows ),
		);
	}

	/**
	 * 给 posts 结果行补列表展示字段：link、thumbnail 占位与 term 的 id 别名。
	 * terms 保持 taxonomy => term 列表的分组结构，交由模板 flatTerms 展平；
	 * 缩略图需要解析 _thumbnail_id 与附件 URL，项目尚未提供该链路，先置空串占位。
	 *
	 * TODO: 从 _thumbnail_id meta 解析附件 URL 后补 thumbnail。
	 *
	 * @param array<string, mixed> $row posts 查询结果行（已带 meta / terms）
	 * @return array<string, mixed> 列表展示行
	 */
	private static function buildListRow( array $row ): array {
		$row['link']      = wkr_get_permalink( $row );
		$row['thumbnail'] = '';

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
