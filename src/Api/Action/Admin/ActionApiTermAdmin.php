<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Api\ActionApiAdmin;
use App\Http\HttpException;
use App\Http\Request;

/**
 * term 写动作基类：只承载三个动作共用的请求分区读取。
 *
 * 管理员身份由 ActionApiAdmin 裁决；操作对象是 term_taxonomy 行，
 * 分类项名称与别名存在 terms 表，由 TermService 一起维护。
 * 目标存在性、分类法与父级合法性由 TermService 在写入时裁决，权限阶段只读身份、不读库。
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
	 * 从请求体取 term 分区里的关联行 ID。
	 *
	 * @param Request $request 当前请求
	 * @return int 关联行 ID，未提供或非法为 0
	 */
	protected function getTermTaxonomyId( Request $request ): int {
		$fields = $this->getTermFields( $request );
		$raw    = $fields['term_taxonomy_id'] ?? $fields['ID'] ?? $fields['id'] ?? null;

		return is_numeric( $raw ) && (int) $raw > 0 ? (int) $raw : 0;
	}

	/**
	 * 清洗单个文本字段值。
	 *
	 * @param mixed $raw 原始字段值
	 * @return string 去空白后的文本
	 */
	protected function getTextValue( mixed $raw ): string {
		return is_string( $raw ) ? trim( $raw ) : '';
	}

	/**
	 * 读取父项 term_id：缺省或空值视为顶级；只接受整数或纯数字字符串，小数、科学计数与负数抛 422。
	 *
	 * @param Request $request 当前请求
	 * @return int 父项 term_id，0 表示顶级
	 */
	protected function getParentId( Request $request ): int {
		$fields = $this->getTermFields( $request );
		if ( ! array_key_exists( 'parent', $fields ) ) {
			return 0;
		}

		$raw = $fields['parent'];
		if ( $raw === '' || $raw === null ) {
			return 0;
		}
		if ( is_int( $raw ) && $raw >= 0 ) {
			return $raw;
		}
		if ( ! is_string( $raw ) || ! ctype_digit( $raw ) ) {
			throw HttpException::validationError( array( 'parent' => 'parent must be a non-negative integer' ) );
		}

		return (int) $raw;
	}
}
