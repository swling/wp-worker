<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Api\ActionApiAdmin;
use App\Http\Request;

/**
 * term 写动作基类：只承载三个动作共用的 term 请求分区与字段读取。
 *
 * 管理员身份由 ActionApiAdmin 裁决；操作对象是 term_taxonomy 行，
 * 分类项名称与别名存在 terms 表，由 TermService 一起维护。
 * 目标存在性与 taxonomy 合法性由 TermService 在写入时裁决，权限阶段只读身份、不读库。
 */
abstract class ActionApiTermAdmin extends ActionApiAdmin {
	/** 已解析的 term 分区，一次请求内复用。 */
	private ?array $termFields = null;

	/**
	 * 取请求体的 term 分区。
	 *
	 * @param Request $request 当前请求
	 * @return array<string, mixed> term 分区
	 */
	protected function getTermFields( Request $request ): array {
		if ( $this->termFields === null ) {
			$body = $request->getBodyData();

			$this->termFields = isset( $body['term'] ) && is_array( $body['term'] ) ? $body['term'] : array();
		}

		return $this->termFields;
	}

	/**
	 * 取 term 分区里的关联行 ID，支持 term_taxonomy_id 与 ID 两种键。
	 *
	 * @param array<string, mixed> $fields term 分区
	 * @return int 关联行 ID，未提供或非法为 0
	 */
	protected function getTermTaxonomyId( array $fields ): int {
		$raw = $fields['term_taxonomy_id'] ?? $fields['ID'] ?? $fields['id'] ?? null;

		return is_numeric( $raw ) && (int) $raw > 0 ? (int) $raw : 0;
	}

	/**
	 * 取 term 分区里的字符串字段。
	 *
	 * @param array<string, mixed> $fields term 分区
	 * @param string $key 字段名
	 * @return string 去空白后的值
	 */
	protected function getTextField( array $fields, string $key ): string {
		return isset( $fields[ $key ] ) && is_string( $fields[ $key ] ) ? trim( $fields[ $key ] ) : '';
	}
}
