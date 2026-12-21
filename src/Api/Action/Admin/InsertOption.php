<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\OptionService;
use InvalidArgumentException;

/**
 * POST /api/action/admin/insert-option
 *
 * 新建选项：请求体 { option: { name, value, autoload } }。
 * 同名选项已存在属于参数错误 400；缺 name / value 返回 422。
 * autoload 取 WP 合法值，缺省 yes；存在性由 Service 裁决，本类只转换错误码。
 */
final class InsertOption extends ActionApiOptionAdmin {
	/** @var string 选项名 */
	private string $name = '';

	/** @var mixed 选项值，保留原始类型交给 Service */
	private mixed $value = null;

	/** @var string autoload 合法值 */
	private string $autoload = 'yes';

	/**
	 * 解析并校验选项字段，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段不合法抛 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$fields = $this->getOptionFields( $request );
		$name   = $this->requireName( $fields );
		if ( ! array_key_exists( 'value', $fields ) ) {
			throw HttpException::validationError( array( 'value' => 'option.value is required' ) );
		}

		$this->name     = $name;
		$this->value    = $fields['value'];
		$this->autoload = $this->getAutoloadValue( $fields, 'yes' );
	}

	/**
	 * 写入选项。
	 * @return array<string, mixed> 新选项 ID 与名称
	 */
	#[\Override]
	protected function execute(): array {
		try {
			$id = ( new OptionService() )->insert( $this->name, $this->value, $this->autoload );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'option_exists', 'Option already exists' );
		}

		return array( 'option_id' => $id, 'name' => $this->name );
	}
}
