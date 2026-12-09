<?php
declare( strict_types=1 );

namespace App\Frontend;

use App\Schema\ContentSchema;
use App\Schema\PostTypes;

/**
 * 详情页 URL 的唯一来源。
 *
 * URL 第一段与标识字段按内容类型声明解释：第一段缺省用类型名，
 * 空串表示根目录单段页面 /{post_name}。声明本身由 App\Schema\ContentSchema 提供；
 * 本类只做 URL 的正反向解析与编码，taxonomy 优先由 PageRouter 判定。
 */
final class Permalink {
	/**
	 * 主题声明的详情标识形态；未声明返回空串。
	 * @param string $postType 内容类型
	 * @return string id / post_name 或空串
	 */
	public static function identifierStyle( string $postType ): string {
		return PostTypes::getUrlIdentifier( $postType );
	}

	/**
	 * 主题声明的 URL 第一段；未声明该类型返回 null，空串表示根目录页面。
	 * @param string $postType 内容类型
	 * @return ?string URL 第一段、空串或 null
	 */
	public static function segment( string $postType ): ?string {
		return ContentSchema::getConfig()['post_type_url_prefix'][ $postType ] ?? null;
	}

	/**
	 * 按 URL 第一段反查 post_type；重复声明取先出现者。
	 * @param string $segment URL 第一段
	 * @return string 内容类型，未找到返回空串
	 */
	public static function typeForSegment( string $segment ): string {
		foreach ( ContentSchema::getConfig()['post_type_url_prefix'] as $postType => $candidate ) {
			if ( $candidate === $segment ) {
				return $postType;
			}
		}

		return '';
	}

	/**
	 * 主题声明为根目录单段页面的内容类型列表。
	 * @return array<int, string> 根目录内容类型列表
	 */
	public static function rootPostTypes(): array {
		$types = array();

		foreach ( ContentSchema::getConfig()['post_type_url_prefix'] as $postType => $segment ) {
			if ( $segment === '' ) {
				$types[] = $postType;
			}
		}

		return $types;
	}

	/**
	 * 校验 URL 第二段并转成模板参数名与查询字段；形态不符返回 null。
	 * id 形态只接受正整数；post_name 接受任意非空 slug，数字 slug 也能访问。
	 *
	 * @param string $style 主题声明的形态
	 * @param string $value URL 第二段
	 * @return ?array{param: string, field: string, value: int|string} 模板参数名、查询字段与值
	 */
	public static function resolve( string $style, string $value ): ?array {
		if ( $style === 'id' ) {
			if ( ! ctype_digit( $value ) || (int) $value < 1 ) {
				return null;
			}

			return array( 'param' => 'id', 'field' => 'ID', 'value' => (int) $value );
		}

		if ( $style === 'post_name' ) {
			if ( $value === '' ) {
				return null;
			}

			return array( 'param' => 'slug', 'field' => 'post_name', 'value' => $value );
		}

		return null;
	}

	/**
	 * 从文章行取 URL 第二段；post_name 形态做 URL 编码。
	 * @param string $style 主题声明的形态
	 * @param array<string, mixed> $post 文章行
	 * @return string URL 第二段，标识缺失或形态未知返回空串
	 */
	public static function identifier( string $style, array $post ): string {
		if ( $style === 'id' ) {
			$id = (int) ( $post['ID'] ?? 0 );

			return $id > 0 ? (string) $id : '';
		}

		if ( $style === 'post_name' ) {
			$slug = (string) ( $post['post_name'] ?? '' );

			return $slug !== '' ? rawurlencode( $slug ) : '';
		}

		return '';
	}

	/**
	 * 生成详情页相对 URL：/{第一段}/{标识}，根目录类型生成 /{标识}。
	 * @param string $postType 内容类型
	 * @param array<string, mixed> $post 文章行
	 * @return string 相对 URL；类型未声明或标识缺失返回空串
	 */
	public static function url( string $postType, array $post ): string {
		$segment = static::segment( $postType );

		if ( $segment === null ) {
			return '';
		}

		$identifier = static::identifier( static::identifierStyle( $postType ), $post );

		if ( $identifier === '' ) {
			return '';
		}

		return $segment === '' ? '/' . $identifier : '/' . $segment . '/' . $identifier;
	}
}
