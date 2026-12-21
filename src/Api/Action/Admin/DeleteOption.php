<?php
declare( strict_types=1 );

namespace App\Api\Action\Admin;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\OptionService;
use InvalidArgumentException;

/**
 * POST /api/action/admin/delete-option
 *
 * 删除已存在的选项，请求体 { option: { name } }。
 * 未知选项名返回 400，缺 name 返回 422。
 * 存在性由 Service 裁决，本类只转换错误码。
 */
final class DeleteOption extends ActionApiOptionAdmin {
	/** @var string 选项名 */
	private string $name = '';

	/**
	 * 解析并校验选项名，写入属性。
	 * @param Request $request 当前请求
	 * @return void 无返回值，缺 name 抛 422
	 */
	#[\Override]
	protected function parseData( Request $request ): void {
		$this->name = $this->requireName( $this->getOptionFields( $request ) );
	}

	/**
	 * 删除选项。
	 * @return array<string, mixed> 选项名
	 */
	#[\Override]
	protected function execute(): array {
		try {
			( new OptionService() )->delete( $this->name );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'option_not_found', 'Option not found' );
		}

		return array( 'name' => $this->name );
	}
}
