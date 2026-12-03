<?php
declare( strict_types=1 );

namespace App\Api;

/**
 * 查询类 API 基类：只读，GET。
 *
 * 与 wnd-frontend 的 query / posts / users API 对应，
 * 统一返回 JSON 中的 data 字段。
 */
abstract class QueryApi extends BaseApi {
	/** @var array<int, string> */
	protected array $methods = array( 'GET' );

	/**
	 * 查询类只做读取，execute() 固定转交 query()。
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	final protected function execute( array $input ): array {
		return $this->query( $input );
	}

	/**
	 * 子类实现具体查询；查不到资源时抛 HttpException。
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	abstract protected function query( array $input ): array;
}
