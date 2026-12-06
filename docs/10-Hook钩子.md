# Hook 钩子

本项目提供一组与 WordPress 同名的钩子函数，让外部挂载代码定制行为，不必修改
`src/` 下的核心代码。钩子分 action 与 filter 两类，共用一套注册表与优先级规则。

## 1. WordPress 的两种钩子

WordPress 官方把钩子的区别概括为：

- action 在流程的某个点执行一段代码，可以产生副作用，但不向调用处返回任何东西；
  对应 `add_action()` 注册、`do_action()` 触发。
- filter 接收一个值，修改后返回，供后续流程继续使用；对应 `add_filter()` 注册、
  `apply_filters()` 触发。回调应该保持隔离，不产生副作用。

在 WordPress 核心里，`add_action()` 只是 `add_filter()` 的别名，`remove_action()` 也是
`remove_filter()` 的别名，两者共用同一张表；真正不同的是触发函数：`do_action()` 只执行
回调、忽略返回值，`apply_filters()` 把返回值串联起来。本项目的实现沿用这个分工，
但不实现 WordPress 的 `all` 标签、嵌套触发期间动态注册等机制。

## 2. worker 模式下的约束

常驻 worker 里进程和注册表都跨请求复用，因此比 WordPress 的单请求模型多三条约束：

1. 注册只在启动期完成。`default-hooks.php` 由 `bootstrap.php` 加载；首个请求进入
   `Application::handle()` 时注册表锁定，之后调用 `add_*` / `remove_*` 会抛
   `LogicException`。要按域名或请求区分行为，请在回调里判断传入的 `Request`，
   不要在请求里临时注册再注销。
2. 回调不保存请求级状态。回调里的静态变量、对象属性、闭包捕获的可变对象都会在
   后续请求中延续，容易串请求。action 只做无状态副作用；要改变数据，用 filter
   返回新值交给调用方。
3. 异常边界不同。filter 回调抛异常不捕获，调用方拿不到确定值，按服务统一的 500
   兜底；action 回调抛异常只写 `exception.log`，其余回调继续执行，不中断本次请求。
   这样外部指标上报之类的副作用出错时不会把正常响应变成 500。

修改 `default-hooks.php` 或核心 PHP 文件后需要重启 worker，常驻进程不会自动重载。

## 3. 挂载点与加载顺序

启动阶段的顺序由 `bootstrap.php` 固定：

1. 注册 `App\` 命名空间自动加载。
2. 引入 `src/Function/hook.php`，定义六个全局函数。
3. 项目根目录存在 `default-hooks.php` 时引入它，挂载代码在这里调用 `add_filter()` 或 `add_action()`。

`default-hooks.php` 是唯一的外部挂载点，文件缺失时跳过加载，不会导致启动失败。
文件里预置了注释示例，取消注释即可生效；定制代码只改这个文件，不改接口类。

## 4. 函数签名

```php
add_filter( string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1 ): void
remove_filter( string $tag, callable $callback, int $priority = 10 ): bool
apply_filters( string $tag, mixed $value, mixed ...$args ): mixed

add_action( string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1 ): void
remove_action( string $tag, callable $callback, int $priority = 10 ): bool
do_action( string $tag, mixed ...$args ): void
```

- 两类回调按优先级从小到大执行，同优先级按注册先后执行。
- filter 的第一个参数总是被过滤的值，返回值成为下一个回调的输入，最后一个返回值
  交回调用方；没有回调时 `apply_filters()` 原样返回。
- action 的参数从第一个开始传，回调的返回值被丢弃；没有回调时 `do_action()` 什么都不做。
- `acceptedArgs` 限制每次传给回调的参数个数，默认 1。filter 若要读接口类名必须显式传 2；
  action 若要同时收 `Request` 与 `Response` 也要传 2。
- `remove_*` 按回调标识与优先级匹配，闭包要用同一个实例才能移除。
- 这六个函数与 WordPress 核心同名，不能在同时加载 WP 核心的进程中使用。

## 5. 响应就绪 action

`wpapi_response_ready` 在 `Application::handle()` 中触发：响应已附带 `meta`、尚未发送，
CORS 头也还没补。回调收到两个参数，需 `acceptedArgs=2`：

- `App\Http\Request $request`：本次请求快照。
- `App\Http\Response $response`：已组装好的响应对象，不可变。

它适合做指标上报、事件记录之类无需改变响应的副作用。要改响应内容或响应头请用 filter；
`Response` 的 `with*()` 方法返回新对象，在 action 里改了也不会写回流程。

```php
add_action( 'wpapi_response_ready', static function ( App\Http\Request $request, App\Http\Response $response ): void {
	// 只做副作用：上报路径与状态码，不修改响应。
}, 10, 2 );
```

预检请求在路由前短路返回，不会触发这个 action。

## 6. 按接口类名改限流参数

过滤器标签是 `wpapi_rate_limit_params`：

- 被过滤的值：`array( 'max' => int, 'window' => int )`，对应窗口内最大请求数与窗口秒数。
- 额外参数：`string $apiClass`，当前接口的完整类名，如 `App\Api\Action\Auth\Login`。
- 回调必须返回数组；只认可其中整数类型的 `max` / `window`，非法字段按接口声明的原值处理。
- `max` 设为 0 或负数表示不限流；`window` 小于 1 时按 1 秒处理。
- 过滤器在方法检测之后、Redis 可用性判断之前执行，因此能按类名关闭或放宽限流。

在 `default-hooks.php` 中只放宽登录接口：

```php
add_filter( 'wpapi_rate_limit_params', static function ( array $params, string $class ): array {
	if ( $class === App\Api\Action\Auth\Login::class ) {
		$params['max']    = 100;
		$params['window'] = 60;
	}

	return $params;
}, 10, 2 );
```

多个定制可以分别注册，也可以共用一个回调按类名分派；回调要短小，不要在里面查库或做耗时操作。
计数键仍是「域名前缀 + IP + 路径」，过滤只改变阈值，不改变计数范围。Redis 不可用时仍一律放行，
详见 `docs/09-运维横切项.md` 的限流章节。

## 7. 代码位置

- 注册表实现：`src/Hook/Registry.php`
- 全局函数：`src/Function/hook.php`
- 外部挂载点：项目根目录 `default-hooks.php`
- 响应就绪 action：`src/Application.php` 的 `handle()`
- 限流接入点：`src/Cache/RateLimiter.php` 的 `check()`；`src/Api/BaseApi.php` 传入接口类名
- 公开可查询的 status：`src/WP/Query/PostsQueryVars.php` 的 `normalizeStatus()` 触发 `wpapi_posts_public_statuses`，默认值为 `array( 'publish' )`；回调接收并返回状态数组，可追加 `draft` 等状态
