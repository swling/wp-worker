<?php
declare( strict_types=1 );

namespace App\Schema;

use App\Frontend\Theme;

/**
 * 项目的内容类型声明：全部 post_type 及其详情标识形态。
 *
 * 声明来自主题 config.php 顶层 post_types，解析与校验由 Theme 负责；本类只提供读取，
 * 并负责反查内容类型注册在哪些 taxonomy 上。不处理 URL、不查数据库。
 */
final class PostTypes {

	/**
	 * 取全部内容类型及其详情标识形态。
	 * @return array<string, string> post_type => 'id' / 'post_name'
	 */
	public static function getAll(): array {
		return Theme::getConfig()['post_type_url_identifier'];
	}

	/**
	 * 取全部内容类型名。
	 * @return array<int, string> post_type 列表
	 */
	public static function getNames(): array {
		return array_keys( static::getAll() );
	}

	/**
	 * 判断内容类型是否已声明。
	 * @param string $postType 内容类型
	 * @return bool 已声明返回 true
	 */
	public static function has( string $postType ): bool {
		return isset( static::getAll()[ $postType ] );
	}

	/**
	 * 取内容类型的详情标识形态。
	 * @param string $postType 内容类型
	 * @return string 'id' / 'post_name'；未声明返回空串
	 */
	public static function getUrlIdentifier( string $postType ): string {
		return static::getAll()[ $postType ] ?? '';
	}

	/**
	 * 反查内容类型注册在哪些 taxonomy 上。
	 * @param string $postType 内容类型
	 * @return array<int, string> 关联的 taxonomy 列表
	 */
	public static function getTaxonomiesFor( string $postType ): array {
		$names = array();

		foreach ( Taxonomies::getAll() as $taxonomy => $postTypes ) {
			if ( in_array( $postType, $postTypes, true ) ) {
				$names[] = $taxonomy;
			}
		}

		return $names;
	}
}
