# Worker 常驻模式与 FPM 模式编码注意事项

本项目同一套 PHP 代码同时支持两种运行方式：

FrankenPHP worker 常驻模式

- 入口：`index.php`（文件末尾按 worker 身份进入循环）。
- 生命周期：进程只启动一次，循环处理多个请求。
- 进程内状态：跨请求保留，必须主动清理请求级状态。

传统 PHP-FPM / CLI 模式

- 入口：`index.php`。
- 生命周期：一次请求一个生命周期，结束即释放。
- 进程内状态：请求结束自动丢弃。

编码时一律按 worker 的严格标准写：只要做到「请求级状态不跨请求残留、异常不外泄、内存不持续增长」，同一套代码在 FPM 下自然也是安全的。反过来按 FPM 习惯写（靠请求结束自动清理、随便用静态变量缓存），在 worker 下就会出现串请求、内存泄漏、进程退出等问题。

## 1. 核心差异与风险

FPM 下每个请求结束时 PHP 会销毁所有变量、释放内存、断开数据库连接，所以很多错误写法不会暴露。worker 下进程常驻：

1. 全局变量、静态属性、对象实例属性会一直留在进程里，上一个请求的数据可能被下一个请求读到。
2. 内存不会随请求结束自动回收，循环引用会累积，长时间运行后内存持续增长。
3. 一个未捕获的异常会直接终止 worker 进程，而不是只影响当前请求。
4. 启动期只执行一次，代码中「只在脚本开头执行一次」的初始化不能再依赖请求触发。
5. 修改 PHP 文件后旧代码仍在常驻进程中，必须重启 worker 才生效。

## 2. 注意事项与本项目处理对照

1. 请求级状态不得放实例属性 / 静态属性 / 全局变量

   worker 下的风险：串请求，读到上一次请求的数据。

   本项目处理：`src/Application.php`、`src/Router.php`。`Config` / `Database` / `Router` 都是 `readonly` 属性，只存共享基础设施；请求数据只通过方法参数传递，不写回实例属性。

   例外：请求级实例（每请求新建、不跨请求复用）可用带类型属性与小方法设置当次请求上下文，如 `src/Verification/AuthCode.php` 的 `setScenario()` / `setCode()` / `setCurrentUserId()` 与 `QueryApi::$resolvedArgs`；设备通道与归一化地址由 `AuthCode::getInstance()` 在构造时固定；不得放静态属性或全局变量。

2. 请求对象每请求重建

   worker 下的风险：复用旧请求对象会带着上次的 method / path / query。

   本项目处理：`src/Http/Request.php`。`Request::fromGlobals()` 每请求从 `$_SERVER` / `$_GET` 重新构造，构造函数私有且属性 `readonly`。

3. 启动期只做一次装配

   worker 下的风险：每请求重复读配置、注册 autoload、建连接会浪费资源。

   本项目处理：`bootstrap.php`、`src/Application.php`、`index.php`。autoload 在 `bootstrap.php` 注册一次；`Application::create()` 读取 `config.php` 并组装依赖，在配置就绪后的首个请求里装配一次，worker 生命周期内复用。未安装时安装请求写出 `config.php`，后续请求才完成装配，因此装配不能在脚本启动期一次性执行。

4. 数据库连接复用

   worker 下的风险：每请求建连开销大；但连接上的请求级数据必须重置。

   本项目处理：`src/DB/Database.php`、`src/DB/LoggedMedoo.php`。`connection()` 懒加载并复用同一个 Medoo 实例；`resetLog()` 在每请求开始时清空查询日志，`logging` 跟随 debug。

5. 请求级统计 / 计数器必须重置

   worker 下的风险：耗时、查询条数会跨请求累加。

   本项目处理：`src/Application.php`、`src/DB/Database.php`。`Application::handle()` 入口 `hrtime()` 重新计时并调用 `resetLog()`；`buildMeta()` 每请求重新生成 `meta`。

6. 异常必须兜底

   worker 下的风险：未捕获异常退出 worker 进程。

   本项目处理：`index.php`、`src/Application.php`、`src/Router.php`。`index.php` 的请求处理器 `catch ( \Throwable )` 并输出 500；`Router` 只转 `HttpException`，`Application` 兜底其它 `Throwable`。

7. 内存回收

   worker 下的风险：循环引用累积导致内存持续增长。

   本项目处理：`index.php`。worker 循环每轮 `frankenphp_handle_request()` 结束后调用 `gc_collect_cycles()`。

8. 输出统一走响应对象

   worker 下的风险：直接 `echo` 会污染响应体，worker 下更难排查。

   本项目处理：`src/Http/Response.php`。业务代码只返回 `Response`，由 `send()` 统一输出状态码、响应头和正文（JSON 信封或 Endpoint 子类定义的格式）；仅未安装转交与装配失败时用纯文本 `echo` 并立即 `return`。

9. worker 启动期必须到达 `frankenphp_handle_request()`

   worker 下的风险：启动期 `return` / `exit` 会让 worker 脚本没机会调用 `frankenphp_handle_request()`。FrankenPHP 将其记为一次启动失败（`has not reached frankenphp_handle_request()`），连续失败后拒绝启动整个服务，浏览器连安装页都打不开。

   本项目处理：`index.php`。启动期只做 `bootstrap.php` 与 `$isWorker` 判定，无条件进入 `while ( frankenphp_handle_request( $handler ) )`；「缺少 `config.php` → 转交 `install.php`」与 `Application::create()` 都放进请求处理器 `$handler`，按请求执行。装配失败只输出 500 纯文本并记日志，不结束 worker，修复配置后下一个请求会自动重试装配。

10. 配置每请求重读

    worker 下的风险：多域名共用 worker 时，若只在启动时读一次配置，所有域名都会拿到启动域名的数据库。

    本项目处理：`src/Application.php`、`config.php`。`handle()` 每请求调用 `Config::fromFile()`，由配置文件按 HTTP_HOST 返回当前域名的配置；`Database` 按 dbIdentity 缓存，同域名复用连接，不同域名各持一条。

11. 响应对象不可变

    worker 下的风险：复用并原地修改响应会串改上一次的数据。

    本项目处理：`src/Http/Response.php`。`withHeader()` / `withMeta()` 都返回新实例，不修改原对象。

12. 不要使用 `$_SESSION` 等全局状态

    worker 下的风险：进程内共享，跨请求污染。

    本项目处理：`src/Api/**`。本服务为无状态 API，不使用 session；参数一律从 `Request` 的查询串读取。

13. Redis 连接复用与失败降级

    worker 下的风险：每请求建连浪费资源；Redis 短暂不可用不应让查询接口 500。

    本项目处理：`src/Cache/QueryCache.php`、`Backend/RedisConnection.php`、`Backend/RedisFactory.php`。连接由 `RedisConnection` 统一持有，`QueryCache` 与 `ObjectCache` 共用；`resetStats()` 每请求只重置命中状态。Redis 异常时本次请求绕过缓存直接查库，并丢弃共享连接供下次重试。

## 3. 关键实现说明

### 3.1 入口与请求循环

两种模式共用 `index.php`，差异只在文件末尾的分支：

```php
// 在请求级 superglobal 覆盖前判定 worker 身份。
$isWorker = ( $_SERVER['FRANKENPHP_WORKER'] ?? '' ) === '1';

if ( $isWorker && function_exists( 'frankenphp_handle_request' ) ) {
	$maxRequests = (int) ( $_SERVER['MAX_REQUESTS'] ?? 0 );

	while ( frankenphp_handle_request( $handler ) ) {
		error_clear_last();

		if ( function_exists( 'libxml_clear_errors' ) ) {
			libxml_clear_errors();
		}

		if ( function_exists( 'http_clear_last_response_headers' ) ) {
			http_clear_last_response_headers();
		}

		mt_srand();

		gc_collect_cycles();

		if ( $maxRequests > 0 && \App\Application::requestCount() >= $maxRequests ) {
			break;
		}
	}

	return;
}

// 非 worker 模式（CLI / PHP-FPM）只处理一次请求。
$handler();
```

要点：

- `$isWorker` 由 FrankenPHP 在 worker 进程注入的 `$_SERVER['FRANKENPHP_WORKER']` 决定，
  HTTP worker 的值为 `1`；必须在脚本顶部、请求级 superglobal 覆盖前判定，FPM / CLI 下直接执行一次处理器。
- `function_exists()` 作为第二道保险，避免非 FrankenPHP 环境误入 worker 循环。
- `$app` 在 `$handler` 内按引用懒装配：未安装时请求转交 `install.php`，不装配应用；`config.php` 就绪后由首个请求调用 `Application::create()` 一次，之后所有请求共享。
- `$handler` 是捕获了 `$app` 的闭包，同样只创建一次；启动期不 `return`、不 `exit`，始终进入下面的循环。
- `MAX_REQUESTS` 在循环前读取。首次调用 `frankenphp_handle_request()` 后 `$_SERVER`
  会被替换成请求级数据，循环内读不到 worker 启动时的环境变量。
- 请求计数由 `Application::requestCount()` 提供：`Application::handle()` 每请求开头递增，
  worker 重启归零。`MAX_REQUESTS` 用它判断是否退出，`GET /api/query/health` 的 `data.requests`
  也读同一个值，便于观察 worker 已经跑了多少请求、离上限还有多少。FPM / CLI 下每次请求都是
  新进程，该值恒为 1，只作参考。
- 每轮结束后清除遗留的引擎状态并调用 `gc_collect_cycles()`；FPM 下请求结束自动释放，无需手动调用。
- 达到请求上限后正常退出，由 FrankenPHP 拉起新 worker，释放第三方库可能累积的内存。

### 3.2 装配失败的边界处理与未安装转交

```php
$app     = null;
$handler = static function () use ( &$app ): void {
	try {
		if ( ! is_file( __DIR__ . '/config.php' ) ) {
			require __DIR__ . '/install.php';
			return;
		}

		if ( ! ( $app instanceof \App\Application ) ) {
			try {
				$app = \App\Application::create();
			} catch ( \Throwable $e ) {
				http_response_code( 500 );
				header( 'Content-Type: text/plain; charset=utf-8' );
				echo 'Application failed to start:' . $e->getMessage() . PHP_EOL;
				error_log( (string) $e );
				return;
			}
		}

		$app->handle();
	} catch ( \Throwable $e ) {
		\App\Logging\Logger::exception( $e );
		http_response_code( 500 );
		echo 'Internal Server Error: ' . $e->getMessage();
	}
};
```

装配失败刻意用纯文本而非 `Response::json()`：此时尚未完成装配，无法保证统一响应可用。
与旧版在启动期 `exit( 1 )` 不同，装配已移入请求处理器，worker 必须先到达
`frankenphp_handle_request()` 才能服务安装请求；因此这里只结束本次响应，保留 worker，
修复 `config.php` 后下一个请求会自动重新装配。未安装时由 `install.php` 统一响应
（安装入口给表单，其它路径给 503），不提前装配应用。

### 3.3 请求级异常兜底

```php
$handler = static function () use ( $app ): void {
	try {
		$app->handle();
	} catch ( \Throwable $e ) {
		error_log( (string) $e );

		http_response_code( 500 );
		echo 'Internal Server Error';
	}
};
```

`Router` 只把预期的 `HttpException` 转成错误 JSON，其它异常冒泡到 `Application` 转成统一 500 响应。最外层 `index.php` 再兜一层，确保即使异常发生在响应构造阶段，worker 也不会退出。

### 3.4 共享基础设施 vs 请求数据

`Application` 持有可变的 `$config`（每请求重读）与按 dbIdentity 索引的 `$databases` 连接缓存；两者都是共享基础设施，不存请求级数据。查询缓存由 `QueryApi` 按需创建，不进应用装配：

```php
private Config $config;

/** @var array<string, Database> */
private array $databases = array();
```

`handle()` 每次请求重读配置、按当前域名取连接，再创建 `Request`；request / input 只作为参数向下传递：

```php
public function handle(): void {
	++static::$requestCount;
	Registry::lock();
	RequestState::reset(); // 无上下文依赖的请求级缓存集中清空

	$startedAt = hrtime( true );
	$this->config = Config::fromFile();
	Token::configure( $this->config );   // 顺带重置令牌标记
	Auth::configure( $this->config );    // 顺带重置当前用户
	$database = $this->databaseFor( $this->config );
	$database->resetLog();               // SQL 日志依赖连接，取得后清

	// ... dispatch ...
}
```

所有静态状态的分类与清理入口集中在 `src/Http/RequestState.php` 的类注释里，新增请求级缓存时同步登记。请求级状态分两种：无上下文依赖的，加进 `RequestState::reset()` 一处清；清理依赖 `Config` / `Request` / 连接的，留在各自装配步骤并在注释里注明。

接口类由 `Router` 在每次分发时 `new $class( $database )`，不跨请求复用；`QueryApi` 在 `execute()` 时才懒创建 `QueryCache`。所以接口类里用实例属性临时存放当前请求数据虽然不会串请求，但仍建议只通过 `validate()` 返回的 `$input` 传递，保持无状态。唯一的例外是 `QueryApi::$resolvedArgs`：`resolveQueryArgs()` 跑完 `pre_query` 的最终参数存在这里，供 `query()` 执行时取用，以保证缓存键与查询同源；因接口类不跨请求复用且每次 `execute()` 都会重写，这个实例字段不串请求。

**全局静态状态清单**（详见 `RequestState` 类注释）：

- 请求级，集中清理：语言解析结果、查询命中统计、运行时对象缓存、请求行缓存、日志上下文（`Logger::$context`），由 `RequestState::reset()` 在每请求开头统一清。
- 请求级，就地清理：当前用户与令牌标记由 `Auth::configure()` / `Token::configure()` 注入配置时重置，SQL 日志由 `Database::resetLog()` 清。
- 进程级，不按请求清：内容模型配置按主题名缓存、文章状态表与内容类型/分类法声明只存英文原文，词表按语言与域缓存，Redis 与数据库连接按配置复用，钩子表启动期锁定，worker 请求计数按进程累计。这些由启动期注册或 `configure()` 注入，清掉会破坏复用；译文只在展示层按需生成，不进入声明缓存。

### 3.5 数据库连接的复用与重置

`Database::connection()` 懒加载并复用 Medoo 实例，避免 worker 下每请求建连。`logging` 跟随 debug 配置，非 debug 模式不产生日志开销：

```php
$this->connection = new LoggedMedoo(
	array(
		// ... 数据库配置 ...
		'logging'  => $this->config->debug,
		'error'    => PDO::ERRMODE_EXCEPTION,
	)
);
```

`LoggedMedoo` 提供 `resetLog()` / `queryCount()` / `loggedQueries()`。`Application::handle()` 每请求开头调用 `resetLog()`，确保 debug 模式下的 `queries` 和 `sql` 只包含当前请求；`buildMeta()` 每请求用 `hrtime()` 重新计时，不复用上一轮的结果。Medoo 的日志本身已记录每条 SQL 的执行秒数，`loggedQueries()` 直接换算成毫秒，不额外计时。

`LoggedMedoo` 同时覆写 `exec()` 处理断线重连：构造时保存原始参数，只读查询（`SELECT`）遇到连接断开（驱动码 2006 / 2013 或典型错误消息）时，用保存的参数重建 PDO 并重试一次。这样 worker 长跑遇到 MySQL `wait_timeout` 断连时，读请求可以自愈，不需要重启 worker。

写操作不自动重试：2013 Lost connection 不能证明服务端尚未执行，重试 `UPDATE` / `INSERT` 可能造成重复写入，即使语句看起来幂等，也可能重复触发触发器或时间戳更新。写操作遇到断连时错误原样抛出，由调用方通过唯一键、事务或业务幂等设计处理。非断连的 SQL 错误同样原样抛出，不会被重连逻辑掩盖。

事务内一律不重连：`LoggedMedoo::transaction()` 用嵌套深度标记事务，最外层负责提交或回滚、内层加入外层事务，深度在 `finally` 归零以免 worker 常驻串态；事务中的 `SELECT` 遇到断连也原样抛出，因为重建 PDO 会丢掉事务边界、重试读可能读到事务外状态。

### 3.6 响应的不可变性

`Response` 保存 payload 数组，`withHeader()` 和 `withMeta()` 都返回新实例：

```php
public function withMeta( array $meta ): static {
	$payload         = $this->payload;
	$payload['meta'] = $meta;

	return new static( $this->status, $payload, $this->headers );
}
```

这样 `Router` 在错误响应上追加响应头、`Application` 追加统计信息时，都不会修改其它地方可能持有的响应对象。

### 3.7 Redis 连接的复用与重置

Redis 连接由 `RedisConnection` 统一持有，`QueryCache` 与 `ObjectCache` 共用同一条，避免 worker 内出现两条长连接。`Application` 每请求注入同一份 `Config`；未经过 `Application` 的全局函数调用会退回读取 `config.php`。

连接参数默认写在 `RedisConnection::DEFAULT_PARAMS`，`configure()` 每请求解析 `wkr_redis_connection_params` 钩子并用最终参数计算连接标识，`get()` 按标识复用连接。

`Application::handle()` 每请求开头调 `RequestState::reset()`，其中 `QueryCache::resetStats()` 与 `ObjectCache::resetRuntime()` 分别重置 `meta.query_cache` 与 `meta.object_cache`，不重建连接。缓存命中状态因此不会跨请求残留。

`RedisFactory` 使用 0.2 秒连接与读取超时。`QueryCache::getOrLoad()` 捕获 `RedisException` / `JsonException` 后把 `meta.query_cache` 记为 `degraded`，`ObjectCache` 捕获 `RedisException` 后标记 `meta.object_cache.status` 为 `degraded` 并返回未命中；两者都调用 `RedisConnection::drop()` 丢弃共享连接，下次使用任一方时重建。Redis 短暂不可用只会让接口退化为无缓存，不会产生 500。

`Invalidator::invalidate()` 面向本机调用方，每次调用建立短连接并在 `finally` 中关闭；它不依赖 `Application` 实例，include `bootstrap.php` 后即可调用。

## 4. 新增功能时的 worker 检查清单

1. 是否把请求级数据（当前用户、参数、ID、token）写进了 `Config` / `Database` / `Router` 或任何启动期单例？有则改为方法参数传递。
2. 是否用了 `static` / 全局变量缓存请求相关的值？有则改为请求级实例，或登记到 `RequestState` 每请求清理；只缓存启动期不可变数据的保留。
3. 新增的计数器 / 日志 / 临时数组是否在每请求开始时重置？无上下文依赖的加进 `RequestState::reset()`，依赖 `Config` / `Request` / 连接的就地清并在注释注明。
4. 新增的异常路径是否最终能被 `Router` 的 `HttpException` 转换或 `Application` 的 `Throwable` 兜底覆盖？
5. 是否有直接 `echo` / `var_dump` 绕过 `Response`？有则改为返回响应对象。
6. 是否用了 `$_SESSION` 或其它 PHP 全局状态？本服务为无状态 API，不应引入。
7. 是否引入了需要每请求重新初始化的第三方库？如果是，确认初始化放在请求处理器内而不是启动期。
8. 是否新增了可能形成循环引用的结构？worker 下虽有 `gc_collect_cycles()`，仍应避免无意义的大对象长期持有。
9. 改动后是否重启了 worker？未重启时运行的仍是旧代码。
10. 是否引入了依赖随机数、最近错误、libxml 错误或上次 HTTP 响应头的逻辑？这些状态跨请求保留，需在每轮结束重置或改用隔离实现。
11. 是否设置了 `MAX_REQUESTS`？长跑 worker 应配置请求上限以释放累积内存。
12. 新增的缓存 / 连接对象是否为启动期共享、请求级状态是否每请求重置？本项目由 `RequestState::reset()` 集中清理无依赖的请求级缓存，连接本身保留；新增请求级缓存时登记到该类。
13. 缓存失效是否只递增代际键、不扫描或删除正文键？调用 `Invalidator::invalidate()` 后应能观察到代际键变化。
14. Redis 不可用时是否绕过缓存直查数据库，而不是返回 500？
15. 需要按站点区分主题钩子时，是否用 `WKR_THEME` 在启动期选定，而不是在请求里注册？

## 5. 已知边界与后续注意

- **数据库连接失效**：worker 长运行时，MySQL 可能因为 `wait_timeout` 主动断开空闲连接。`LoggedMedoo` 已覆写 `exec()`：仅对 `SELECT` 在识别驱动错误码 2006 / 2013 或典型错误消息后，用保存的构造参数重建 PDO 并重试一次；写操作与非断连错误原样抛出，重试仍失败也直接抛出。该处理只针对连接断开，不掩盖真正的 SQL 错误，也不会因断连响应丢失而重复写入。
- **内存增长与请求上限**：PHP 及第三方库可能泄漏内存。通过 worker 的 `env` 传入 `MAX_REQUESTS`（如 500），脚本达到上限后正常退出，由 FrankenPHP 拉起新 worker。也可使用 Caddyfile 的 `max_requests` 选项，但它是实验性配置。
- **引擎状态遗留**：FrankenPHP 会重置 `$_GET` / `$_POST` / `$_SERVER` 等超全局变量，但 `$_ENV` 与随机数生成器跨请求保留。每轮结束已清除最近错误、libxml 错误、上次 HTTP 响应头并重新播种。新增代码生成安全敏感值应使用 `random_int()` / `random_bytes()`，不要用 `mt_rand()` / `rand()` / `lcg_value()`。
- **配置与代码热更新**：worker 模式下 `config.php` 每请求重读，改完立即生效；业务 PHP 文件的修改需要重启 worker 才生效。FPM 模式下每次请求都会重新加载文件，不存在此问题。
- **Redis 不可用**：worker 侧不会因此 500，查询直接走数据库，`meta.query_cache` 与 `meta.object_cache.status` 共用 `off`（未启用、扩展缺失或全局 `cache.ttl` 非正）与 `degraded`（连不上 / 读写失败）；缓存未命中期间数据库负载会上升，需监控 Redis 可用性。失效方法写入失败时只记错误日志，旧缓存靠 TTL 自然过期。
- **debug 信息的敏感性**：`config.php` 的 `app.debug` 为 `true` 时响应会带异常消息、SQL 语句和查询条数，生产环境务必保持 `false`。

## 6. Worker 启动配置

worker 入口就是 `index.php`，不需要单独的 worker 文件。

独立二进制：

```bash
frankenphp php-server --worker /path/to/index.php --watch="/path/to/app/**/*.php"
```

Docker：

```bash
docker run -e FRANKENPHP_CONFIG="worker /app/index.php" ...
```

请求上限通过 Caddyfile 的 `env` 传入（环境变量默认暴露到 `$_SERVER`）：

```caddyfile
{
	frankenphp {
		worker {
			file /app/index.php
			num 4
			env MAX_REQUESTS 500
		}
	}
}
```

`--watch` 适合开发阶段自动重启；生产环境修改代码或配置后需主动重启 worker。
也可用 Caddy admin API 优雅重启：`curl -X POST http://localhost:2019/frankenphp/workers/restart`。

多域名共用一套代码、按站点拆 worker 池并注入 `WKR_THEME` 的做法见
`docs/15-多域名绑定配置.md`。

## 7. 相关文档

- 启动与运行配置：`docs/01-启动与配置.md`
- 请求链路与路由：`docs/02-请求链路与路由.md`
- 新增接口与编码约定：`docs/04-新增接口指南.md`
- Redis 缓存与失效方法：`docs/07-Redis缓存与失效通知.md`
- 多域名与主题绑定：`docs/15-多域名绑定配置.md`
