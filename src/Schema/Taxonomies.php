<?php
declare( strict_types=1 );

namespace App\Schema;

use App\Frontend\Theme;

/**
 * 项目的分类法声明：全部 taxonomy 及其关联的内容类型。
 *
 * 声明来自主题 config.php 顶层 taxonomies，解析与校验由 Theme 负责；本类只提供读取，
 * 并负责取某个分类法关联的内容类型。不处理 URL、不查数据库。
 */
final class Taxonomies {

	/**
	 * 取全部分类法及其关联的内容类型。
	 * @return array<string, array<int, string>> taxonomy => post_type 列表
	 */
	public static function getAll(): array {
		return Theme::getConfig()['taxonomy_post_types'];
	}

	/**
	 * 取全部分类法名。
	 * @return array<int, string> taxonomy 列表
	 */
	public static function getNames(): array {
		return array_keys( static::getAll() );
	}

	/**
	 * 判断分类法是否已声明。
	 * @param string $taxonomy 分类法名
	 * @return bool 已声明返回 true
	 */
	public static function has( string $taxonomy ): bool {
		return isset( static::getAll()[ $taxonomy ] );
	}

	/**
	 * 取分类法关联的内容类型；未声明返回空数组。
	 * @param string $taxonomy 分类法名
	 * @return array<int, string> 关联的 post_type 列表
	 */
	public static function getPostTypesFor( string $taxonomy ): array {
		return static::getAll()[ $taxonomy ] ?? array();
	}
}
