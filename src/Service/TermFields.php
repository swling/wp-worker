<?php
declare( strict_types=1 );

namespace App\Service;

use App\Service\AbstractService;
use App\Service\ServiceException;
use function __;

/**
 * 分类项核心字段清洗：只做归一化、字符清洗与列宽校验，不查库、不判权限、不写库。
 * 供 TermService 写入与文章编辑页提交标签共用，避免同一字段出现多套清洗口径。
 */
final class TermFields {
	/** @var int terms.name 的 varchar(200) 列宽上限 */
	public const NAME_MAX_LENGTH = 200;

	/** @var int terms.slug 的 varchar(200) 列宽上限，追加后缀时同样受此约束 */
	public const SLUG_MAX_LENGTH = 200;

	/**
	 * 清洗并校验分类项名称：去首尾空白，为空或超过列宽抛 422。
	 *
	 * @param string $name 分类项名称的原始输入，trim 后再判空与按字符计数
	 * @return string 可查重并写入 terms.name 的名称
	 */
	public static function sanitizeName( string $name ): string {
		$name = trim( $name );
		if ( $name === '' ) {
			throw static::fieldValidationError( 'name', __( 'Name is required', 'wkr' ) );
		}
		if ( preg_match( '/^.{' . ( static::NAME_MAX_LENGTH + 1 ) . ',}/us', $name ) === 1 ) {
			throw static::fieldValidationError( 'name', __( 'Name may not be longer than 200 characters', 'wkr' ) );
		}

		return $name;
	}

	/**
	 * 清洗 slug 并按列宽截断：先转小写与连字符归一，再按字符截到列宽上限。
	 * 清洗后为空串由调用方决定回落名称或拒绝，本方法不判必填。
	 *
	 * @param string $slug 表单提交的显式 slug 或由名称派生的文本
	 * @return string 可写入 terms.slug 的候选别名，空串表示不含可用字符
	 */
	public static function sanitizeSlug( string $slug ): string {
		$slug = AbstractService::sanitizeSlug( $slug );

		return static::truncateSlug( $slug, static::SLUG_MAX_LENGTH );
	}

	/**
	 * 按字符截断 slug，避免追加后缀后超出 terms.slug 的列宽；按字符而非字节截取以免切碎中文。
	 *
	 * @param string $slug      待截断的 slug，要求为合法 UTF-8
	 * @param int    $maxLength 允许保留的最大字符数，追加后缀时扣除后缀长度
	 * @return string 截断后的 slug，未超长时原样返回
	 */
	public static function truncateSlug( string $slug, int $maxLength ): string {
		if ( preg_match( '/^.{' . $maxLength . '}/us', $slug, $matches ) === 1 ) {
			return $matches[0];
		}

		return $slug;
	}

	/**
	 * 清洗并校验显式提交的 slug，清洗后为空抛 422 Slug is required。
	 *
	 * @param string $slug 更新分类项时提交的别名，经清洗与截断后写入 terms.slug
	 * @return string 可写入 terms.slug 的别名，长度不超过列宽
	 */
	public static function requireSlug( string $slug ): string {
		$slug = static::sanitizeSlug( $slug );
		if ( $slug === '' ) {
			throw static::fieldValidationError( 'slug', __( 'Slug is required', 'wkr' ) );
		}

		return $slug;
	}

	/**
	 * 构造字段校验失败的 422 异常，统一 validation_failed 错误码与单字段 errors 形状。
	 *
	 * @param string $field   出错字段名，供前端把消息定位到具体输入
	 * @param string $message 已翻译的字段错误消息
	 * @return ServiceException 由调用方抛出，经 Router 映射为带 errors 的 422 响应
	 */
	public static function fieldValidationError( string $field, string $message ): ServiceException {
		return new ServiceException( 'validation_failed', __( 'Data validation failed', 'wkr' ), 422, array( $field => $message ) );
	}
}
