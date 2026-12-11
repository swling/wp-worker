<?php
declare( strict_types=1 );

namespace App\Schema;

/**
 * 项目的内容类型声明：全部 post_type、详情标识形态与写入开关。
 *
 * 声明由 ContentSchema 合并内置基础与主题 config.php 后提供；本类只提供读取，
 * 并负责反查内容类型注册在哪些 taxonomy 上。不处理 URL、不查数据库。
 */
final class PostTypes {

	/**
	 * 取全部内容类型及其详情标识形态。
	 * @return array<string, string> post_type => 'id' / 'post_name'
	 */
	public static function getAll(): array {
		return ContentSchema::getConfig()['post_type_url_identifier'];
	}

	/**
	 * 取全部内容类型名。
	 * @return array<int, string> post_type 列表
	 */
	public static function getNames(): array {
		return array_keys( static::getAll() );
	}

	/**
	 * 取全部内容类型的完整定义。
	 * @return array<string, array<string, mixed>> post_type 到声明属性
	 */
	public static function getDefinitions(): array {
		return ContentSchema::getConfig()['post_type_definitions'];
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
	 * 取内容类型的标签原文，展示方按所在域调 __() 翻译；未声明返回空串。
	 * @param string $postType 内容类型
	 * @return string 英文原文
	 */
	public static function getLabel( string $postType ): string {
		return (string) ( static::getDefinitions()[ $postType ]['label'] ?? '' );
	}

	/**
	 * 取内容类型的词表域，内置为 wkr，主题声明可指定自己的域名。
	 * @param string $postType 内容类型
	 * @return string 词表域；未声明返回空串
	 */
	public static function getTextDomain( string $postType ): string {
		return (string) ( static::getDefinitions()[ $postType ]['text_domain'] ?? '' );
	}

	/**
	 * 判断内容类型是否允许经写接口创建；未声明或显式关闭时返回 false。
	 * @param string $postType 内容类型
	 * @return bool 允许写入返回 true
	 */
	public static function isWritable( string $postType ): bool {
		$definition = static::getDefinitions()[ $postType ] ?? array();

		return (bool) ( $definition['writable'] ?? false );
	}

	/**
	 * 取允许写入的内容类型名，保持声明顺序。
	 * @return array<int, string> 可写类型列表
	 */
	public static function getWritableNames(): array {
		$names = array();

		foreach ( static::getDefinitions() as $postType => $definition ) {
			if ( ! empty( $definition['writable'] ) ) {
				$names[] = $postType;
			}
		}

		return $names;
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
