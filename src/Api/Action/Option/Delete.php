<?php
declare( strict_types=1 );

namespace App\Api\Action\Option;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\OptionService;
use InvalidArgumentException;

/**
 * POST /api/action/option/delete
 *
 * 删除已存在的选项，请求体 { option: { name } }。
 * 未知选项名返回 400，缺 name 返回 422。
 * 存在性由 Service 裁决，本类只转换错误码。
 */
final class Delete extends OptionAdminActionApi {
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		return array( 'name' => $this->requireName( $this->getOptionFields( $request ) ) );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		try {
			( new OptionService() )->delete( (string) $input['name'] );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'option_not_found', 'Option not found' );
		}

		return array( 'name' => $input['name'] );
	}
}
