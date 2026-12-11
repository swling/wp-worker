<?php
declare( strict_types=1 );

namespace App\Api\Action\Option;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\OptionService;
use InvalidArgumentException;

/**
 * POST /api/action/option/insert
 *
 * 新建选项：请求体 { option: { name, value, autoload } }。
 * 同名选项已存在属于参数错误 400；缺 name / value 返回 422。
 * autoload 取 WP 合法值，缺省 yes；存在性由 Service 裁决，本类只转换错误码。
 */
final class Insert extends OptionAdminActionApi {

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

		$autoload = $this->getAutoloadValue( $fields, 'yes' );

		return array( 'name' => $name, 'value' => $fields['value'], 'autoload' => $autoload );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function execute( array $input ): array {
		try {
			$id = ( new OptionService() )->insert( (string) $input['name'], $input['value'], (string) $input['autoload'] );
		} catch ( InvalidArgumentException $e ) {
			throw HttpException::badRequest( 'option_exists', 'Option already exists' );
		}

		return array( 'option_id' => $id, 'name' => $input['name'] );
	}
}
