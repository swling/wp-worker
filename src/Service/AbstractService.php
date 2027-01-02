<?php
declare( strict_types=1 );

namespace App\Service;

/**
 * 写入服务基类：只放各服务共用的字段清洗，不访问数据库、不判权限、不组响应。
 */
abstract class AbstractService {
	/**
	 * 清洗文本字段：非字符串按空串处理。
	 *
	 * @param mixed $value 原始输入
	 * @return string 去空白后的文本
	 */
	protected function normalizeText( mixed $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * 清洗整数字段：非数字按 0 处理。
	 *
	 * @param mixed $value 原始输入
	 * @return int 归一化后的整数
	 */
	protected function normalizeInteger( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * 清洗 ID 列表：只保留正整数并去重。
	 *
	 * @param mixed $value 原始输入
	 * @return array<int, int> 去重后的正整数列表
	 */
	protected function normalizeIdList( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$ids = array();
		foreach ( $value as $item ) {
			if ( is_numeric( $item ) && (int) $item > 0 ) {
				$ids[] = (int) $item;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * 清洗 slug：转小写，空白转连字符，只保留 Unicode 字母数字、连字符与下划线。
	 * 公开为静态方法供字段类（TermFields）共用同一字符口径，服务内仍可调用。
	 *
	 * @param string $value 原始输入
	 * @return string 清洗后的 slug，可能为空串
	 */
	public static function sanitizeSlug( string $value ): string {
		$slug = strtolower( trim( $value ) );
		$slug = preg_replace( '/\s+/u', '-', $slug ) ?? '';
		$slug = preg_replace( '/[^\p{L}\p{N}_-]+/u', '', $slug ) ?? '';

		return trim( $slug, '-_' );
	}
}
