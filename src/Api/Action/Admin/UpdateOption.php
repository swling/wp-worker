<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\OptionService;
use InvalidArgumentException;

/**
 * POST /api/action/admin/update-option
 *
 * 更新已存在的选项，请求体 { option: { name, value, autoload } }。
 * autoload 可选，提供时一并改写，不提供则保留原值；未知选项名 400，缺字段 422。
 * 存在性由 Service 裁决，本类只转换错误码。
 */
final class UpdateOption extends ActionApiOptionAdmin {
	/** @var string 选项名 */
	private string $name = '';

	/** @var mixed 选项值，保留原始类型交给 Service */
	private mixed $value = null;

	/** @var ?string 未提供时为 null，表示保留原 autoload */
	private ?string $autoload = null;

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
		$this->autoload = $this->getAutoloadValue( $fields );
	}

	/**
	 * 更新选项。
	 * @return array<string, mixed> 选项名
	 */
	#[\Override]
	protected function execute(): array {
		try {
			( new OptionService() )->update( $this->name, $this->value, $this->autoload );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'option_not_found', 'Option not found' );
		}

		return array( 'name' => $this->name );
	}
}
