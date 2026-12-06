<?php
declare( strict_types=1 );

namespace App;

use App\Auth\Token;
use App\Cache\ObjectCache;
use App\Cache\QueryCache;
use App\Cache\RedisConnection;
use App\DB\Database;
use App\Http\Cors;
use App\Http\Request;
use App\Http\Response;
use App\Hook\Registry;
use App\Logging\ErrorHandler;
use App\Logging\Logger;
use App\WP\Auth;
use Exception;
use Throwable;

/**
 * 应用装配与请求入口。
 *
 * 多域名适配：config.php 内部按 HTTP_HOST 决定数据库与 Redis 配置（与
 * wp-config.php 同一思路），因此每个请求重新读取一次配置（opcache 缓存
 * 编译结果，开销可忽略），框架代码不感知域名，拿到什么配置就用什么。
 * Database 按 dbIdentity 缓存复用，同一域名的请求不重复建连；兼容
 * FrankenPHP worker 的常驻内存模式，请求级状态不保存在实例属性上。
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
	 * @throws Exception 配置文件缺失时中断启动。
	 */
	public static function create(): static {
		// 配置缺失或结构异常时尽早失败，避免 worker 进入请求循环后反复报错。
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
	 * 单个请求入口：重读配置、分发路由、统一兜底异常并输出响应。
	 * @return void 无返回值，直接输出响应
	 */
	public function handle(): void {
		++static::$requestCount;

		// 首个请求开始后禁止再注册钩子：worker 常驻进程里请求级注册会泄漏到后续请求。
		Registry::lock();

		$startedAt = hrtime( true );
		$request   = Request::fromGlobals();
		Logger::setRequest( $request );

		// 每请求重读 config.php：域名 -> 数据库/Redis 的映射由配置文件按
		// HTTP_HOST 自行决定。Redis 连接按连接标识各持一条，域名间切换零重建。
		$this->config = Config::fromFile();
		RedisConnection::configure( $this->config );
		Token::configure( $this->config );
		Auth::configure( $this->config );

		// 预检在路由前短路：避免被 BaseApi 的方法检测挡成 405，也不建立数据库连接。
		$preflight = Cors::handle( $request );
		if ( $preflight !== null ) {
			$preflight->send();
			return;
		}

		$database = $this->databaseFor( $this->config );
		$database->resetLog();
		QueryCache::resetStats();
		ObjectCache::resetRuntime();

		try {
			// 旧代码习惯直接引用全局 $wpdb；建连失败等异常统一走下面的兜底。
			$GLOBALS['wpdb'] = $database->wpdb();

			$response = ( new Router( $database, $this->config->apiOnly ) )->dispatch( $request );
		} catch ( Throwable $e ) {
			// Router 已转换 HttpException；这里只兜底未预期异常，debug 模式才暴露具体消息。
			Logger::exception( $e );
			$response = Response::error(
				'internal_error',
				$this->config->debug ? $e->getMessage() : '服务器内部错误',
				500
			);
		}

		$response = $response->withMeta( $this->buildMeta( $startedAt, $database ) );

		// 响应已定型但尚未发送：action 只做副作用，要改响应请用 filter。
		Registry::doAction( 'wpapi_response_ready', $request, $response );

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
	 * 汇总本次请求的耗时（毫秒）；debug 模式额外带上查询条数、具体 SQL 与每条 SQL 的执行耗时。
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

		if ( $this->config->debug ) {
			$meta['queries'] = $database->queryCount();
			$meta['sql']     = $database->loggedQueries();
		}

		return $meta;
	}
}
