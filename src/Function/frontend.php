<?php
declare( strict_types=1 );

use App\Frontend\Permalink;
use App\Frontend\Theme;

/**
 * 主题模板的常用函数。
 *
 * 链接一律按当前主题 config.php 的 routes 声明生成：详情 URL 的形态由 post_type 决定，
 * 分类 URL 只在已声明的 taxonomy 上生成。主题模板只输出 HTML，不拼接查询条件。
 */

/**
 * 取内容详情页 URL：按主题声明输出 /{post_type}/{id|post_name}。
 *
 * @param array<string, mixed> $post posts 查询返回的文章行
 * @return string 相对 URL；类型未声明或标识缺失时返回空串
 */
function wkr_get_permalink( array $post ): string {
	return Permalink::url( (string) ( $post['post_type'] ?? '' ), $post );
}

/**
 * 取分类页 URL：按主题声明输出 /{taxonomy}/{slug}。
 *
 * @param array<string, mixed> $term 含 taxonomy 与 slug 的 term 行
 * @return string 相对 URL；分类法未声明或别名缺失时返回空串
 */
function wkr_get_term_link( array $term ): string {
	$taxonomy = (string) ( $term['taxonomy'] ?? '' );

	if ( ! isset( Theme::routes()['taxonomies'][ $taxonomy ] ) ) {
		return '';
	}

	$slug = (string) ( $term['slug'] ?? '' );

	return $slug !== '' ? '/' . $taxonomy . '/' . rawurlencode( $slug ) : '';
}

/**
 * 把 meta 值列表转成可直接展示的字符串。
 *
 * 标量按原值输出，多个值用逗号连接，数组或对象用 JSON，便于展示序列化 meta。
 *
 * @param array<int, mixed> $values meta_key 对应的值列表
 * @return string 可直接放进 HTML 的字符串
 */
function wkr_meta_value( array $values ): string {
	$parts = array();

	foreach ( $values as $value ) {
		if ( is_scalar( $value ) ) {
			$parts[] = (string) $value;
			continue;
		}

		$parts[] = (string) json_encode( $value, JSON_UNESCAPED_UNICODE );
	}

	return implode( ', ', $parts );
}

/**
 * 输出可直接放进 href 的内容详情 URL。
 *
 * @param array<string, mixed> $post posts 查询返回的文章行
 * @return string HTML 转义后的相对 URL
 */
function wkr_permalink( array $post ): string {
	return htmlspecialchars( wkr_get_permalink( $post ), ENT_QUOTES, 'UTF-8' );
}

/**
 * 输出可直接放进 href 的分类 URL。
 *
 * @param array<string, mixed> $term 含 taxonomy 与 slug 的 term 行
 * @return string HTML 转义后的相对 URL
 */
function wkr_term_link( array $term ): string {
	return htmlspecialchars( wkr_get_term_link( $term ), ENT_QUOTES, 'UTF-8' );
}

/**
 * 取当前路径的分页地址：保留原有查询参数，替换 paged。
 *
 * @param int $page 目标页码
 * @return string 相对 URL；页码小于 1 返回空串
 */
function wkr_get_paged_url( int $page ): string {
	if ( $page < 1 ) {
		return '';
	}

	$uri   = (string) ( $_SERVER['REQUEST_URI'] ?? '/' );
	$parts = explode( '?', $uri, 2 );
	$query = array();

	if ( isset( $parts[1] ) ) {
		parse_str( $parts[1], $query );
	}

	$query['paged'] = $page;

	return $parts[0] . '?' . http_build_query( $query );
}

/**
 * 输出可直接放进 href 的分页地址。
 *
 * @param int $page 目标页码
 * @return string HTML 转义后的相对 URL
 */
function wkr_paged_url( int $page ): string {
	return htmlspecialchars( wkr_get_paged_url( $page ), ENT_QUOTES, 'UTF-8' );
}
