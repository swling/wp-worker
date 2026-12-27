<?php
declare( strict_types=1 );

namespace App;

use App\Api\BaseApi;
use App\DB\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Service\ServiceException;
use InvalidArgumentException;
use ReflectionClass;

/**
 * 约定式路由器。
 *
 * 路径只负责定位接口类：普通模式下 /api/ 后的每一段拼成 App\Api\...\Class；
 * 纯 API 站点（app.api_only）直接把整个路径拼成类路径，不再要求 /api 前缀。
 * /api 之后紧跟 extra 段时，按主题 API 解析成 App\Theme\Api\...\Class，
 * 类文件由当前主题目录加载；该规则对所有 API 类型生效，模块、查询、动作一致。
 * 完整路径必须精确对应一个存在的类，否则 404。
 * 所有业务参数一律走查询串，路径里不出现参数段。
 * 接口抛出的 HttpException、领域层 ServiceException 与遗留 InvalidArgumentException
 * 在此统一转成错误响应；其它异常继续冒泡给 Application。
 */
final class Router {
	private const API_PREFIX   = '/api';
	private const EXTRA_SEGMENT = 'extra';

	private readonly Database $database;

	private readonly bool $apiOnly;

	/**
	 * @param Database $database 当前请求对应的数据库连接
	 * @param bool $apiOnly 是否为纯 API 站点，路径不带 /api 前缀
	 */
	public function __construct( Database $database, bool $apiOnly = false ) {
		$this->database = $database;
		$this->apiOnly  = $apiOnly;
	}

	// ----------------------------------------------------------------------
	// 请求分发
	// ----------------------------------------------------------------------

	/**
	 * 路由入口：解析路径 -> 定位接口类 -> 交给 API 处理。
	 * @param Request $request 当前请求
	 * @return Response 路由匹配后得到的响应
	 */
	public function dispatch( Request $request ): Response {
		$segments = $this->parseSegments( $request->getPath() );

		if ( $segments === array() ) {
			return $this->notFoundResponse();
		}

		$class = $this->findApi( $segments );

		if ( $class === null ) {
			return $this->apiNotFoundResponse( $segments );
		}

		return $this->invokeApi( $class, $request );
	}

	/**
	 * 校验接口类约束，然后实例化并调用。
	 *
	 * HttpException、ServiceException 与 InvalidArgumentException 都是预期错误，在这里就地转换；
	 * 逻辑错误与基础设施故障留给 Application 兜底。
	 *
	 * @param Request $request 当前请求
	 * @param class-string $class 接口类名
	 * @return Response 接口执行后的响应
	 */
	private function invokeApi( string $class, Request $request ): Response {
		if ( ! $this->isValidApi( $class ) ) {
			return $this->invalidApiResponse();
		}

		$api = new $class( $this->database );

		try {
			return $api->handle( $request );
		} catch ( HttpException $e ) {
			return $e->toResponse();
		} catch ( ServiceException $e ) {
			return $this->serviceErrorResponse( $e );
		} catch ( InvalidArgumentException $e ) {
			return HttpException::badRequest( 'invalid_argument', $e->getMessage() )->toResponse();
		}
	}

	/**
	 * 把服务层业务异常映射为统一错误响应，保留状态码、错误码与字段错误。
	 * @param ServiceException $e 服务层业务异常
	 * @return Response 由本异常构造的错误响应
	 */
	private function serviceErrorResponse( ServiceException $e ): Response {
		$http         = new HttpException( $e->status, $e->errorCode, $e->getMessage() );
		$http->errors = $e->errors;

		return $http->toResponse();
	}

	/**
	 * 接口类必须继承 BaseApi，且不能是抽象类。
	 *
	 * @param class-string $class 待校验的接口类名
	 * @return bool 类是否存在且为可实例化的 API 子类
	 */
	private function isValidApi( string $class ): bool {
		return is_subclass_of( $class, BaseApi::class )
			&& ! ( new ReflectionClass( $class ) )->isAbstract();
	}

	// ----------------------------------------------------------------------
	// 路径解析
	// ----------------------------------------------------------------------

	/**
	 * 去掉可选的 /api/ 前缀，拆成非空路径段。
	 *
	 * 普通模式要求 /api/ 开头，非 /api/ 路径返回空数组统一当作 404；
	 * 纯 API 站点把整个路径当作接口路径，没有前缀可去掉。
	 *
	 * @param string $path 请求路径
	 * @return array<int, string>
	 */
	private function parseSegments( string $path ): array {
		if ( $this->apiOnly ) {
			return $this->splitPath( ltrim( $path, '/' ) );
		}

		if ( ! str_starts_with( $path, static::API_PREFIX . '/' ) ) {
			return array();
		}

		return $this->splitPath( substr( $path, strlen( static::API_PREFIX ) + 1 ) );
	}

	/**
	 * 把相对路径按 / 拆成非空段。
	 * @param string $path 已去掉前缀的接口路径
	 * @return array<int, string>
	 */
	private function splitPath( string $path ): array {
		$segments = array();

		foreach ( explode( '/', $path ) as $segment ) {
			if ( $segment !== '' ) {
				$segments[] = $segment;
			}
		}

		return $segments;
	}

	// ----------------------------------------------------------------------
	// 类路径匹配
	// ----------------------------------------------------------------------

	/**
	 * 路径段必须完整对应一个类。
	 *
	 * 不做最长匹配，也不把任何段当作参数：多一段、少一段都是 404。
	 * 例如 /api/query/user/profile 命中 App\Api\Query\User\Profile
	 * （纯 API 站点为 /query/user/profile）；多一段则不会命中，参数要用 ?id=1 传。
	 *
	 * @param array<int, string> $segments
	 * @return class-string|null
	 */
	private function findApi( array $segments ): ?string {
		$class = $this->buildClass( $segments );

		return $class !== null && class_exists( $class ) ? $class : null;
	}

	/**
	 * 把一组路径段拼成 App\Api\...\Class 或 App\Theme\Api\...\Class。
	 *
	 * extra 段固定在 /api 之后的第一段，标记主题 API，本身不进入类名；
	 * 其余段统一按 PascalCase 解析，任何一段不合法时返回 null。
	 *
	 * @param array<int, string> $parts
	 * @return class-string|null
	 */
	private function buildClass( array $parts ): ?string {
		$names = array();
		$theme = false;

		foreach ( $parts as $index => $part ) {
			if ( $index === 0 && $part === static::EXTRA_SEGMENT ) {
				$theme = true;
				continue;
			}

			$name = static::normalizeSegment( $part );

			if ( $name === null ) {
				return null;
			}

			$names[] = $name;
		}

		$prefix = $theme ? 'App\\Theme\\Api\\' : 'App\\Api\\';

		return $prefix . implode( '\\', $names );
	}

	/**
	 * 单段路径转 PascalCase：user-profile => UserProfile。
	 *
	 * 只允许字母、数字、-、_；数字开头不是合法 PHP 类名，返回 null。
	 * @param string $segment 单个路径段
	 * @return ?string 规范化后的类名片段，非法返回 null
	 */
	private static function normalizeSegment( string $segment ): ?string {
		if ( preg_match( '/^[A-Za-z0-9_-]+$/', $segment ) !== 1 ) {
			return null;
		}

		$name = str_replace( array( '-', '_' ), ' ', $segment );
		$name = ucwords( $name );
		$name = str_replace( ' ', '', $name );

		return preg_match( '/^[A-Za-z_][A-Za-z0-9]*$/', $name ) === 1 ? $name : null;
	}

	// ----------------------------------------------------------------------
	// 错误响应
	// ----------------------------------------------------------------------

	/**
	 * 普通模式下路径不是 /api/ 开头，或路径没有有效路径段（纯 API 站点仅后者）。
	 * @return Response 404 响应
	 */
	private function notFoundResponse(): Response {
		return Response::error( 'not_found', 'Endpoint not found', 404 );
	}

	/**
	 * 路径合法，但没有找到对应的接口类。
	 *
	 * 错误码 endpoint_not_found 属于对外契约，内部术语调整时保持不变。
	 *
	 * @param array<int, string> $segments 请求路径段
	 * @return Response 404 接口不存在响应
	 */
	private function apiNotFoundResponse( array $segments ): Response {
		return Response::error( 'endpoint_not_found', 'Endpoint not found: ' . implode( '/', $segments ), 404 );
	}

	/**
	 * 类存在，但不满足 BaseApi 约束。
	 * @return Response 500 非法接口响应
	 */
	private function invalidApiResponse(): Response {
		return Response::error( 'invalid_endpoint', 'Endpoint class must extend App\\Api\\BaseApi and must not be abstract', 500 );
	}
}
