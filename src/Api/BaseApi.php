<?php
declare( strict_types=1 );

namespace App\Api;

use App\Auth\Auth;
use App\Auth\AuthUser;
use App\Auth\Token;
use App\DB\Database;
use App\Http\Cookie;
use App\Http\HttpException;
use App\Http\RateLimiter;
use App\Http\Request;
use App\Http\Response;

/**
 * 所有 API 类型的抽象根基类。
 *
 * 只负责固定请求处理流程：方法检测、权限检测、数据校验、业务执行、响应组装。
 * 具体职责由 QueryApi / ActionApi 等子类决定。
 * API 层的预期错误抛 HttpException；领域层业务裁决抛 ServiceException；
 * 遗留参数校验异常 InvalidArgumentException 由 Router 统一兜底映射，
 * 未预期异常由 Application 兜底转 500。详见 docs/22-异常处理规范.md。
 */
abstract class BaseApi {
	/** @var array<int, string> */
	protected array $methods = array( 'GET' );

	// 限流阈值属于接口自身策略：默认 0 不限流，需要防刷的接口自己覆盖；
	// 外部可用 wkr_rate_limit_params 过滤器按接口类名调整。
	protected int $rateLimitMax    = 0;
	protected int $rateLimitWindow = 60;

	protected readonly Database $database;

	// 请求级身份在 handle() 中解析一次并记为属性，子类直接读；匿名为 null。
	protected ?AuthUser $currentUser = null;

	/**
	 * @param Database $database 当前请求对应的数据库连接
	 */
	public function __construct( Database $database ) {
		$this->database = $database;
	}

	/**
	 * 模板方法：固定编排 方法检测 -> 权限检测 -> 参数校验 -> 业务执行 -> 响应组装。
	 *
	 * final 防止子类改写流程；任一步抛预期异常即由 Router 统一转成错误响应。
	 */
	final public function handle( Request $request ): Response {
		$this->checkMethod( $request );
		if ( $request->getMethod() === 'POST' && ! $request->isSameOrigin() ) {
			throw HttpException::forbidden( 'invalid_origin', '请求来源不被允许' );
		}

		RateLimiter::check( $request, $this->rateLimitMax, $this->rateLimitWindow, static::class );
		Token::refreshFromRequest( $request );
		// 身份由 Application::handle() 统一解析；这里只读请求级结果填属性，不额外查库。
		$this->currentUser = Auth::getCurrentUser();
		$this->checkAccess( $request );

		// 解析与执行由各体系基类编排（Action/Query/Module/Endpoint 各自的语义方法），
		// 统一入口只有 process()：字段落到属性，执行方法无参读属性。
		$response = $this->respond( $this->process( $request ) );

		// 浏览器令牌走 httpOnly cookie；只有 Bearer 客户端才回读续签头，
		// 避免同源脚本借普通 API 响应拿到可长期使用的令牌。
		$renewedToken = Token::getRenewedToken();
		if ( $renewedToken !== null && Token::requestUsesBearer() ) {
			$response = $response->withHeader( 'X-Renewed-Token', $renewedToken );
		}

		if ( Token::shouldClearCookie() && ! Token::requestUsesBearer() ) {
			return Cookie::forget( $response->withHeader( 'Cache-Control', 'no-store' ), $request );
		}

		$cookieToken = Token::requestUsesBearer() ? null : Token::getCookieToken();
		if ( $cookieToken !== null ) {
			$response = $response->withHeader( 'Cache-Control', 'no-store' );

			return Cookie::attach( $response, $request, $cookieToken, Token::getTtl() );
		}

		return $response;
	}

	/**
	 * 响应组装：默认输出 JSON 信封。
	 *
	 * 非 JSON 输出（纯文本、图片等）由子类覆盖本方法并调用 Response::raw()，
	 * 输出类型因此由子类决定，而 handle() 的流程编排保持不变。
	 * @param mixed $data 接口返回数据
	 * @return Response 统一 JSON 响应
	 */
	protected function respond( mixed $data ): Response {
		return Response::json( $data );
	}

	/**
	 * 请求方法检测。由类属性 $methods 声明允许的方法，不允许时抛 405 异常。
	 * @param Request $request 当前请求
	 * @return void 无返回值，方法不符抛 405
	 */
	protected function checkMethod( Request $request ): void {
		if ( in_array( $request->getMethod(), $this->methods, true ) ) {
			return;
		}

		throw HttpException::methodNotAllowed( $this->methods );
	}

	/**
	 * 权限检测钩子。默认放行，需要鉴权的类型或角色基类覆盖。
	 * @param Request $request 当前请求
	 * @return void 无返回值，鉴权失败抛 401 / 403
	 */
	protected function checkAccess( Request $request ): void {
	}

	/**
	 * 统一业务处理入口：由各体系基类实现，编排「解析请求到属性 -> 无参执行」两步。
	 *
	 * 插件的 Action / Query / Module / Endpoint 各有独立基类与语义方法，本项目用
	 * 一个 handle 模板统一编排，但把这一步收口成单一 process()，各体系在 process() 内
	 * 调用自己的 parseData() 与 execute()/query()/do()，执行方法一律无参读属性。
	 *
	 * @param Request $request 当前请求
	 * @return mixed 交给 respond() 组装响应
	 */
	abstract protected function process( Request $request ): mixed;
}
