<?php
declare( strict_types=1 );

namespace App\Frontend;

use App\Schema\ContentSchema;
use App\Schema\PostTypes;

/**
 * 详情页 URL 的唯一来源。
 *
 * URL 第一段与标识字段按内容类型声明解释：第一段缺省用类型名，
 * 空串表示单段页面 /{post_name}。声明本身由 App\Schema\ContentSchema 提供；
 * 本类只做 URL 的正反向解析与编码，taxonomy 优先由 PageRouter 判定。
 */
final class Permalink {
	/**
	 * 取主题声明的 URL 第一段前缀；未声明该类型返回 null，空串表示单段页面。
	 * @param string $postType 内容类型
	 * @return ?string URL 前缀、空串或 null
	 */
	public static function getUrlPrefix( string $postType ): ?string {
		return ContentSchema::getConfig()['post_type_url_prefix'][ $postType ] ?? null;
	}

	/**
	 * 按 URL 前缀反查内容类型；重复声明取先出现者。
	 * @param string $prefix URL 第一段前缀
	 * @return string 内容类型，未找到返回空串
	 */
	public static function getPostTypeByPrefix( string $prefix ): string {
		foreach ( ContentSchema::getConfig()['post_type_url_prefix'] as $postType => $candidate ) {
			if ( $candidate === $prefix ) {
				return $postType;
			}
		}

		return '';
	}

	/**
	 * 校验 URL 标识段并转成模板参数名与查询字段；形态不符返回 null。
	 * id 形态只接受正整数；post_name 接受任意非空 slug，数字 slug 也能访问。
	 *
	 * @param string $urlIdentifier 主题声明的标识形态，id 或 post_name
	 * @param string $value URL 标识段
	 * @return ?array{param: string, field: string, value: int|string} 模板参数名、查询字段与值
	 */
	public static function parseUrlIdentifier( string $urlIdentifier, string $value ): ?array {
		if ( $urlIdentifier === 'id' ) {
			if ( ! ctype_digit( $value ) || (int) $value < 1 ) {
				return null;
			}

			return array( 'param' => 'id', 'field' => 'ID', 'value' => (int) $value );
		}

		if ( $urlIdentifier === 'post_name' ) {
			if ( $value === '' ) {
				return null;
			}

			return array( 'param' => 'slug', 'field' => 'post_name', 'value' => $value );
		}

		return null;
	}

	/**
	 * 从文章行拼 URL 标识段；post_name 形态做 URL 编码。
	 * @param string $urlIdentifier 主题声明的标识形态，id 或 post_name
	 * @param array<string, mixed> $post 文章行
	 * @return string URL 标识段，标识缺失或形态未知返回空串
	 */
	public static function buildUrlIdentifier( string $urlIdentifier, array $post ): string {
		if ( $urlIdentifier === 'id' ) {
			$id = (int) ( $post['ID'] ?? 0 );

			return $id > 0 ? (string) $id : '';
		}

		if ( $urlIdentifier === 'post_name' ) {
			$slug = (string) ( $post['post_name'] ?? '' );

			return $slug !== '' ? rawurlencode( $slug ) : '';
		}

		return '';
	}

	/**
	 * 生成文章相对 URL：/{前缀}/{标识段}，单段页面类型生成 /{标识段}。
	 * @param string $postType 内容类型
	 * @param array<string, mixed> $post 文章行
	 * @return string 相对 URL；类型未声明或标识缺失返回空串
	 */
	public static function buildPostUrl( string $postType, array $post ): string {
		$prefix = static::getUrlPrefix( $postType );

		if ( $prefix === null ) {
			return '';
		}

		$identifier = static::buildUrlIdentifier( PostTypes::getUrlIdentifier( $postType ), $post );

		if ( $identifier === '' ) {
			return '';
		}

		return $prefix === '' ? '/' . $identifier : '/' . $prefix . '/' . $identifier;
	}
}
