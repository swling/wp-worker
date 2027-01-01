# Hook 钩子

本项目提供一组与 WordPress 同名的钩子函数，让外部挂载代码定制行为，不必修改
`src/` 下的核心代码。钩子分 action 与 filter 两类，共用一套注册表与优先级规则。

## 1. WordPress 的两种钩子

WordPress 官方把钩子的区别概括为：

- action 在流程的某个点执行回调，用于通知、上报等附加处理；
  对应 `add_action()` 注册、`do_action()` 触发。
- filter 接收一个值，返回新值供后续流程使用；对应 `add_filter()` 注册、
  `apply_filters()` 触发。回调应只处理传入的值，不依赖或修改外部状态。

在 WordPress 核心里，`add_action()` 只是 `add_filter()` 的别名，`remove_action()` 也是
`remove_filter()` 的别名，两者共用同一张表；真正不同的是触发函数：`do_action()` 只执行
回调、忽略返回值，`apply_filters()` 把返回值串联起来。本项目的实现沿用这个分工，
但不实现 WordPress 的 `all` 标签、嵌套触发期间动态注册等机制。

## 2. worker 模式下的约束

常驻 worker 里进程和注册表都跨请求复用，因此比 WordPress 的单请求模型多三条约束：

1. 注册只在启动期完成。`default-hooks.php` 由 `bootstrap.php` 加载；首个请求进入
   `Application::handle()` 时注册表锁定，之后调用 `add_*` / `remove_*` 会抛
   `LogicException`。要按域名或请求区分行为，请在回调里判断传入的 `Request`，
   不要在请求里临时注册再注销。要按站点注册完全不同的回调，用下面的主题钩子
   （启动期按 `WKR_THEME` 选定主题），同样不在请求里注册。
2. 回调不保存请求级状态。回调里的静态变量、对象属性、闭包捕获的可变对象都会在
   后续请求中延续，容易串请求。action 回调不保存请求级状态；要改变流程中的数据，
   用 filter 返回新值交给调用方。
3. 异常边界不同。filter 回调抛异常不捕获，调用方拿不到确定值，按服务统一的 500
   兜底；action 回调抛异常只写 `exception.log`，其余回调继续执行，不中断本次请求。
   这样外部指标上报之类的附加处理出错时不会把正常响应变成 500。

修改 `default-hooks.php` 或核心 PHP 文件后需要重启 worker，常驻进程不会自动重载。

## 3. 挂载点与加载顺序

启动阶段的顺序由 `bootstrap.php` 固定：

1. 注册 `App\` 命名空间自动加载。
2. 引入 `src/Function/hook.php`，定义六个全局函数。
3. 项目根目录存在 `default-hooks.php` 时引入它，挂载代码在这里调用 `add_filter()` 或 `add_action()`。
4. 按 `WKR_THEME` 选定主题，引入 `themes/{主题}/hooks.php`，缺失时跳过。

`default-hooks.php` 是项目级挂载点，所有 worker 共用；主题钩子是站点级挂载点，
按主题区分。两类文件缺失都不阻断启动，预置示例取消注释即可生效；定制代码不改接口类。

主题在启动期由 `WKR_THEME` 环境变量确定，同一 worker 生命周期内不变：

- 取值是 `themes/` 下的目录名，只允许字母、数字、连字符与下划线；未设置时用 `default`，名字非法时跳过主题加载。
- 主题钩子与项目钩子进同一张注册表，按优先级执行，都能用具名函数或闭包，没有每请求重复声明的问题。
- 同一 worker 池内多个域名共用一个主题；域名间的数据库等差异仍由 `config.php` 按 `HTTP_HOST` 区分。
- 要让不同主题跑不同的 worker，在 FrankenPHP 按站点配置独立 worker 池并各自注入 `WKR_THEME`，
  见 `docs/15-多域名绑定配置.md`。

`themes/default/` 是内置主题：对 `wkr_posts_request` 追加 `/* theme:default */` 便于在日志里确认当前加载的主题，经 `wkr_posts_pre_query` 给未指定排序的 radio 列表设 `total_views`，并经 `wkr_admin_menu` 追加 Demo 菜单。其他主题在自己的 `themes/{主题}/hooks.php` 里写各自的钩子。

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
- action 的参数从第一个开始传，回调执行附加处理；没有回调时 `do_action()` 什么都不做。
- `acceptedArgs` 限制每次传给回调的参数个数，默认 1。filter 若要读接口类名必须显式传 2；
  action 若要同时收 `Request` 与 `Response` 也要传 2。
- `remove_*` 按回调标识与优先级匹配，闭包要用同一个实例才能移除。
- 这六个函数与 WordPress 核心同名，不能在同时加载 WP 核心的进程中使用。

## 5. 响应就绪 action

`wkr_response_ready` 在 `Application::handle()` 中触发：响应已附带 `meta`、尚未发送，
CORS 头也还没补。回调收到两个参数，需 `acceptedArgs=2`：

- `App\Http\Request $request`：本次请求快照。
- `App\Http\Response $response`：已组装好的响应对象，不可变。

它适合做指标上报、事件记录之类附加处理。要改响应内容或响应头请直接改接口类；
`Response` 的 `with*()` 方法返回新对象，action 没有把它交回流程的通道。

```php
add_action( 'wkr_response_ready', static function ( App\Http\Request $request, App\Http\Response $response ): void {
	// 上报本次请求的路径与状态码，不改响应。
}, 10, 2 );
```

预检请求在路由前短路返回，不会触发这个 action。

## 6. 按接口类名改限流参数

过滤器标签是 `wkr_rate_limit_params`：

- 被过滤的值：`array( 'max' => int, 'window' => int )`，对应窗口内最大请求数与窗口秒数。
- 额外参数：`string $apiClass`，当前接口的完整类名，如 `App\Api\Action\Auth\Login`。
- 回调必须返回数组；只认可其中整数类型的 `max` / `window`，非法字段按接口声明的原值处理。
- `max` 设为 0 或负数表示不限流；`window` 小于 1 时按 1 秒处理。
- 过滤器在方法检测之后、Redis 可用性判断之前执行，因此能按类名关闭或放宽限流。

在 `default-hooks.php` 中只放宽登录接口：

```php
add_filter( 'wkr_rate_limit_params', static function ( array $params, string $class ): array {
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
- 项目级挂载点：项目根目录 `default-hooks.php`
- 主题级挂载点：`themes/{主题}/hooks.php`，由 `bootstrap.php` 按 `WKR_THEME` 加载
- 响应就绪 action：`src/Application.php` 的 `handle()`
- 附件存储扩展点：`src/Service/AttachmentService.php` 的 `buildAttachmentUrl()` 触发 `wkr_attachment_url`；物理文件删除复用 Row 自带的 `wkr_before_attachment_delete`（`src/DB/Row.php` 的 `delete()`，传 where 数组，`acceptedArgs=2` 可再收写前旧行），OSS 附件扩展点在 `default-hooks.php` 顶部由 `OssService::registerHooks()` 注册 `rewriteUrl()` 与 `deleteFile()`，URL 拼装、链接签名与远端删除由 `OssService` 完成，厂商签名实例由 `OssGetway` 产出。签名不设钩子。
- 限流接入点：`src/Http/RateLimiter.php` 的 `check()`；`src/Api/BaseApi.php` 传入接口类名
- 文章状态声明：`src/Schema/PostStatuses.php` 的 `getAll()` 触发 `wkr_post_statuses`，内置状态带 public / private / protected / internal / 展示 / 可写 / 发布态属性，主题可覆盖或新增
- 公开可查询的 status：`src/Permission/PostQueryPermission.php` 的 `applyQueryScope()` 触发 `wkr_posts_public_statuses`，默认值为 `PostStatuses::getPublicNames()`（即 `array( 'publish' )`）；回调接收并返回状态数组，可追加 `draft` 等状态
