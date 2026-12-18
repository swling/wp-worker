<?php
declare( strict_types=1 );

namespace App\Schema;

/**
 * 项目的分类法声明：全部 taxonomy 及其关联的内容类型。
 *
 * 声明由 ContentSchema 合并内置基础与主题 config.php 后提供；本类只提供读取，
 * 并负责取某个分类法关联的内容类型。不处理 URL、不查数据库。
 */
final class Taxonomies {

	/**
	 * 取全部分类法及其关联的内容类型。
	 * @return array<string, array<int, string>> taxonomy => post_type 列表
	 */
	public static function getAll(): array {
		return ContentSchema::getConfig()['taxonomy_post_types'];
	}

	/**
	 * 取全部分类法名。
	 * @return array<int, string> taxonomy 列表
	 */
	public static function getNames(): array {
		return array_keys( static::getAll() );
	}

	/**
	 * 取全部分类法的标签原文，展示方按所在域调 __() 翻译。
	 * @return array<string, string> taxonomy 到英文原文
	 */
	public static function getLabels(): array {
		$labels = array();

		foreach ( ContentSchema::getConfig()['taxonomy_definitions'] as $taxonomy => $definition ) {
			$labels[ $taxonomy ] = (string) ( $definition['label'] ?? '' );
		}

		return $labels;
	}

	/**
	 * 取分类法的标签原文；未声明返回空串。
	 * @param string $taxonomy 分类法名
	 * @return string 英文原文
	 */
	public static function getLabel( string $taxonomy ): string {
		return static::getLabels()[ $taxonomy ] ?? '';
	}

	/**
	 * 取分类法标签的词表域；未声明返回空串。
	 * @param string $taxonomy 分类法名
	 * @return string 词表域
	 */
	public static function getTextDomain( string $taxonomy ): string {
		$definitions = ContentSchema::getConfig()['taxonomy_definitions'];

		return (string) ( $definitions[ $taxonomy ]['text_domain'] ?? '' );
	}

	/**
	 * 分类法是否层级结构：层级的表单用联动下拉，非层级的用标签输入。
	 * 未声明的分类法按非层级处理，与 WP register_taxonomy 的缺省一致。
	 *
	 * @param string $taxonomy 分类法名
	 * @return bool 层级结构返回 true
	 */
	public static function isHierarchical( string $taxonomy ): bool {
		$definitions = ContentSchema::getConfig()['taxonomy_definitions'];

		return (bool) ( $definitions[ $taxonomy ]['hierarchical'] ?? false );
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
