<?php
declare( strict_types=1 );

namespace App\Api;

use App\Http\HttpException;
use App\Http\Request;
use App\Service\ServiceException;

/**
 * 动作类 API 基类：写操作，POST。
 *
 * 对齐插件 Wnd_Action 的契约：parseData() 把请求字段解析为具名属性，
 * execute() 无参读属性执行，checkXxx() 做权限。数据不经数组层层传递，
 * 类的属性即声明了它要什么、处理什么。
 */
abstract class ActionApi extends BaseApi {
	/** @var array<int, string> */
	protected array $methods = array( 'POST' );

	/**
	 * 编排解析与执行两步：与插件 Wnd_Action 构造函数调 parse_data()、do_action() 调 execute() 同形。
	 * @param Request $request 当前请求
	 * @return mixed 执行结果，交给 respond() 组装响应
	 */
	#[\Override]
	final protected function process( Request $request ): mixed {
		$this->parseData( $request );

		return $this->execute();
	}

	/**
	 * 解析请求字段并写入类属性，只做校验与赋值，不查库、不执行业务。
	 * @param Request $request 当前请求
	 * @return void 无返回值，字段不合法抛 HttpException
	 */
	abstract protected function parseData( Request $request ): void;

	/**
	 * 业务执行：读取类属性完成写入，不接收任何传参。
	 * @return mixed 执行结果
	 */
	abstract protected function execute(): mixed;

	/**
	 * 把服务层业务异常统一转成 HTTP 异常，保留状态码、错误码与字段错误。
	 * @param ServiceException $e 服务层业务异常
	 * @return never 总是抛出 HttpException
	 */
	protected function throwServiceError( ServiceException $e ): never {
		$http         = new HttpException( $e->status, $e->errorCode, $e->getMessage() );
		$http->errors = $e->errors;
		throw $http;
	}
}
