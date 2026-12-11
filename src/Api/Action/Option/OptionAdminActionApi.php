<?php
declare( strict_types=1 );

namespace App\Api\Action\Option;

use App\Api\AdminActionApi;
use App\Http\HttpException;
use App\Http\Request;

/**
 * 选项写动作基类：只承载三个动作共用的管理员身份、请求分区与字段读取。
 *
 * 存在性由 OptionService 在写入时裁决，Action 的 execute 把业务异常转成 400；
 * 权限阶段只判管理员身份，不读库。
 */
abstract class OptionAdminActionApi extends AdminActionApi {
	/**
	 * WP 6.6 起 autoload 的合法列值；yes / no 保留向后兼容。
	 *
	 * @var array<int, string>
	 */
	private const AUTOLOAD_VALUES = array( 'yes', 'no', 'on', 'off', 'auto', 'auto-on', 'auto-off' );

	/** 已解析的 option 分区，一次请求内复用。 */
	private ?array $optionFields = null;

	/**
	 * 取请求体的 option 分区。
	 *
	 * @param Request $request 当前请求
	 * @return array<string, mixed> option 分区
	 */
	protected function getOptionFields( Request $request ): array {
		if ( $this->optionFields === null ) {
			$body = $request->getBodyData();

			$this->optionFields = isset( $body['option'] ) && is_array( $body['option'] ) ? $body['option'] : array();
		}

		return $this->optionFields;
	}

	/**
	 * 取 option 分区里的字符串字段。
	 *
	 * @param array<string, mixed> $fields option 分区
	 * @param string $key 字段名
	 * @return string 去空白后的值
	 */
	protected function getTextField( array $fields, string $key ): string {
		return isset( $fields[ $key ] ) && is_string( $fields[ $key ] ) ? trim( $fields[ $key ] ) : '';
	}

	/**
	 * 取必填选项名，缺失返回 422。
	 *
	 * @param array<string, mixed> $fields option 分区
	 * @return string 选项名
	 */
	protected function requireName( array $fields ): string {
		$name = $this->getTextField( $fields, 'name' );
		if ( $name === '' ) {
			throw HttpException::validationError( array( 'name' => 'option.name is required' ) );
		}

		return $name;
	}

	/**
	 * 取 autoload：未提供时回退默认值，非法值返回 422。
	 *
	 * @param array<string, mixed> $fields option 分区
	 * @param ?string $defaultValue 缺省值；null 表示不修改现有 autoload
	 * @return ?string 规范化后的 autoload
	 */
	protected function getAutoloadValue( array $fields, ?string $defaultValue = null ): ?string {
		$autoload = $this->getTextField( $fields, 'autoload' );
		if ( $autoload === '' ) {
			return $defaultValue;
		}
		if ( ! in_array( $autoload, self::AUTOLOAD_VALUES, true ) ) {
			throw HttpException::validationError( array( 'autoload' => 'Invalid autoload' ) );
		}

		return $autoload;
	}
}
