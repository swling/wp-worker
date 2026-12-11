<?php
declare( strict_types=1 );

namespace App\Api\Action\Option;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\OptionService;
use InvalidArgumentException;

/**
 * POST /api/action/option/update
 *
 * 更新已存在的选项，请求体 { option: { name, value, autoload } }。
 * autoload 可选，提供时一并改写，不提供则保留原值；未知选项名 400，缺字段 422。
 * 存在性由 Service 裁决，本类只转换错误码。
 */
final class Update extends OptionAdminActionApi {
	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$fields = $this->getOptionFields( $request );
		$name   = $this->requireName( $fields );
		if ( ! array_key_exists( 'value', $fields ) ) {
			throw HttpException::validationError( array( 'value' => 'option.value is required' ) );
		}

		return array( 'name' => $name, 'value' => $fields['value'], 'autoload' => $this->getAutoloadValue( $fields ) );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		$autoload = $input['autoload'];
		if ( $autoload !== null ) {
			$autoload = (string) $autoload;
		}
		try {
			( new OptionService() )->update( (string) $input['name'], $input['value'], $autoload );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'option_not_found', 'Option not found' );
		}

		return array( 'name' => $input['name'] );
	}
}
