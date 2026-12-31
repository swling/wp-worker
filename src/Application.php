<?php
declare( strict_types=1 );

namespace App;

use App\Auth\Token;
use App\Cache\Backend\CacheBackendFactory;
use App\Cache\ObjectCache;
use App\Cache\QueryCache;
use App\DB\Database;
use App\Frontend\PageRouter;
use App\Frontend\SiteUrl;
use App\Http\Cors;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\RequestState;
use App\Http\Response;
use App\Hook\Registry;
use App\Logging\ErrorHandler;
use App\Logging\Logger;
use App\Auth\Auth;
use RuntimeException;
use Throwable;

/**
 * 应用装配与请求入口。
 *
 * 多域名适配：config.php 内部按 HTTP_HOST 决定数据库与缓存配置（与
 * wp-config.php 同一思路），因此每个请求重新读取一次配置（opcache 缓存
 * 编译结果，开销可忽略），框架代码不感知域名，拿到什么配置就用什么。
 * Database 按 dbIdentity 缓存复用，同一域名的请求不重复建连；Redis 连接由
 * RedisConnection 按最终连接参数在进程内复用，供 QueryCache 与 ObjectCache 共用。
 * 兼容 FrankenPHP worker 的常驻内存模式，请求级状态不保存在实例属性上。
 */
final class Application {
	private Config $config;

	// worker 进程自启动以来处理的请求数，每请求在 handle() 开头递增；重启即归零。
	private static int $requestCount = 0;

	/**
	 * 数据库连接缓存：dbIdentity => Database。
	 *
	 * @var array<string, Database>
	 */
	private array $databases = array();

	/**
	 * @param Config $config 应用配置
	 */
	private function __construct( Config $config ) {
		$this->config = $config;
	}

	/**
	 * 启动期工厂：检查并读取 config.php，构造应用实例。
	 *
	 * @return static 应用实例，配置缺失时抛异常中断启动
	 * @throws RuntimeException 配置文件缺失时中断启动。
	 */
	public static function create(): static {
		// 配置缺失或结构异常时尽早失败，不装配应用。
		$config = Config::fromFile();
		ErrorHandler::install( $config );

		return new static( $config );
	}

	/**
	 * 当前 worker 进程累计处理的请求数；health 接口与 MAX_REQUESTS 判断共用。
	 * @return int worker 启动以来累计处理的请求数
	 */
	public static function requestCount(): int {
		return static::$requestCount;
	}

	/**
	 * 单个请求入口：按固定流程编排请求上下文、配置、预检、分发与响应输出。
	 * @return void 无返回值，直接输出响应
	 */
	public function handle(): void {
		// 1. 入口前置：worker 计数在每请求开头累加，首个请求后禁止再注册钩子；
		//    无上下文依赖的请求级缓存统一在此清空，清单见 RequestState。
		++static::$requestCount;
		Registry::lock();
		RequestState::reset();

		// 2. 请求上下文：创建请求并挂到日志，耗时从这里开始计。
		$startedAt = hrtime( true );
		$request   = Request::fromGlobals();
		Logger::setRequest( $request );

		// 3. 每请求配置：按 HTTP_HOST 重读 config.php，再注入缓存后端与鉴权组件。
		//    Token / Auth 的 configure 顺带重置令牌标记与当前用户，属就地清理，清单见 RequestState。
		$this->config = Config::fromFile();
		CacheBackendFactory::configure( $this->config );
		Token::configure( $this->config );
		Auth::configure( $this->config );
		// 注入前端所有 URL 的统一基准，供 home_url() 与静态资源 URL 使用，无查询开销。
		SiteUrl::configure( $this->config->homeUrl );

		// 4. 预检短路：避免被方法检测挡成 405，也不建立数据库连接。
		$preflight = Cors::handle( $request );
		if ( $preflight !== null ) {
			$preflight->send();
			return;
		}

		// 5. 请求级状态重置：连接按域名复用，SQL 日志依赖连接，取得后清空；
		//    其余请求级缓存已在第 1 步由 RequestState 统一清。
		$database = $this->databaseFor( $this->config );
		$database->resetLog();
		// 挂上全局 $wpdb 供兼容代码读取，早于身份解析，让 Auth 也能走表类与 meta 缓存。
		$GLOBALS['wpdb'] = $database->wpdb();

		// 6. 身份解析：一次填充请求级用户，供全局权限函数与后续鉴权共用；无令牌不查库。
		Auth::resolveUser( $request, $database );

		// 7. 路由分发：未预期异常由 dispatch() 转成 500，debug 模式才暴露消息。
		$response = $this->dispatch( $request, $database );

		// 8. 响应元信息：统一带耗时，debug 模式追加查询统计与 SQL。
		$response = $response->withMeta( $this->buildMeta( $startedAt, $database ) );

		// 9. 响应就绪 action：供外部做上报、记录等附加处理，不改响应。
		Registry::doAction( 'wkr_response_ready', $request, $response );

		// 10. 发送：统一补 CORS 头；预检已短路，这里只处理正常响应。
		Cors::apply( $request, $response )->send();
	}

	/**
	 * 取得当前配置对应的 Database：同一数据库配置（dbIdentity 相同）复用
	 * 已建立的连接，不同域名绑定不同数据库时各自持有连接。
	 * @param Config $config 当前请求的配置
	 * @return Database 当前配置对应的 Database，同 dbIdentity 复用连接
	 */
	private function databaseFor( Config $config ): Database {
		$id = $config->dbIdentity();

		return $this->databases[ $id ] ??= new Database( $config );
	}

	/**
	 * 入口分流：admin 恒定走前端，api_only 站点的其余路径全走 API。
	 * admin 路径的识别仍由前端路由器提供，避免前缀规则出现两份。
	 *
	 * @param string $path 请求路径
	 * @param bool $apiOnly 是否为纯 API 站点
	 * @return bool true 走 API 路由，false 走前端路由
	 */
	public static function isApiPath( string $path, bool $apiOnly ): bool {
		if ( PageRouter::isAdminPath( $path ) || PageRouter::isSettingsPath( $path ) ) {
			return false;
		}

		if ( $apiOnly ) {
			return true;
		}

		return $path === '/api' || str_starts_with( $path, '/api/' );
	}

	/**
	 * 按路径分流到 API 或前端，并按分流结果输出错误响应：
	 * API 走 JSON 错误信封，前端走 HTML 错误页；未预期异常统一记日志并转 500。
	 *
	 * @param Request $request 当前请求
	 * @param Database $database 当前请求使用的数据库连接
	 * @return Response 路由响应或异常兜底响应
	 */
	private function dispatch( Request $request, Database $database ): Response {
		$isApi = static::isApiPath( $request->getPath(), $this->config->apiOnly );

		try {
			if ( $isApi ) {
				return ( new Router( $database, $this->config->apiOnly ) )->dispatch( $request );
			}

			return ( new PageRouter() )->dispatch( $request );
		} catch ( HttpException $e ) {
			if ( $isApi ) {
				return $e->toResponse();
			}

			return $this->htmlErrorResponse( $e->status, $e );
		} catch ( Throwable $e ) {
			Logger::exception( $e );

			if ( $isApi ) {
				return Response::error(
					'internal_error',
					$this->config->debug ? $e->getMessage() : 'Internal Server Error',
					500
				);
			}

			return $this->htmlErrorResponse( 500, $e );
		}
	}

	/**
	 * 构造前端 HTML 错误页：状态码加一行简短说明，与 API 的错误信息暴露口径一致。
	 * 预期错误输出异常消息；未预期异常仅 debug 模式输出消息，并转义后写入正文。
	 * @param int $status HTTP 状态码
	 * @param ?Throwable $e 触发错误页的异常
	 * @return Response HTML 错误响应
	 */
	private function htmlErrorResponse( int $status, ?Throwable $e ): Response {
		$message = 'Internal Server Error';

		if ( $e instanceof HttpException ) {
			$message = $e->getMessage();
		} elseif ( $this->config->debug && $e !== null ) {
			$message = $e->getMessage();
		}

		$body = '<h1>' . $status . '</h1>';

		if ( $message !== '' ) {
			$body .= '<p>' . htmlspecialchars( $message, ENT_QUOTES, 'UTF-8' ) . '</p>';
		}

		return Response::raw( $body, 'text/html; charset=utf-8', $status );
	}

	/**
	 * 汇总本次请求的耗时（毫秒）、查询缓存状态与对象缓存统计；
	 * debug 模式额外带上对象缓存分组明细、查询条数、具体 SQL 与每条 SQL 的执行耗时。
	 *
	 * @param int $startedAt 请求开始时的 hrtime 纳秒
	 * @param Database $database 当前请求的数据库连接
	 * @return array<string, mixed>
	 */
	private function buildMeta( int $startedAt, Database $database ): array {
		$meta = array(
			'duration' => round( ( hrtime( true ) - $startedAt ) / 1e6, 3 ),
		);

		$meta = array_merge( $meta, QueryCache::meta() );
		// 独立键输出：meta.query_cache 只反映查询缓存层，meta.object_cache 涵盖 Row / Rows 等底层缓存。
		$meta['object_cache'] = ObjectCache::meta( $this->config->debug );

		if ( $this->config->debug ) {
			$meta['queries'] = $database->queryCount();
			$meta['sql']     = $database->loggedQueries();
		}

		return $meta;
	}
}
