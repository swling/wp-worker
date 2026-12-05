# 新增 API 接口说明

本项目采用约定式路由：路径直接映射为类路径，不维护路由表，也不需要在
新增接口时修改任何注册代码。新增一个 API 的动作就是在对应职责目录下
新建一个类文件。

所有业务参数一律走查询串，路径只表示接口身份，不携带参数。

## 1. 类型化路径映射

路径第一段是 API 职责类型，对应 `src/Api/` 下的第一级目录：

```text
/api/query/post?id=1            -> App\Api\Query\Post            -> src/Api/Query/Post.php
/api/query/posts                -> App\Api\Query\Posts           -> src/Api/Query/Posts.php
/api/query/user?id=1            -> App\Api\Query\User            -> src/Api/Query/User.php
/api/query/user/profile?id=1    -> App\Api\Query\User\Profile    -> src/Api/Query/User/Profile.php
/api/action/auth/login          -> App\Api\Action\Auth\Login     -> src/Api/Action/Auth/Login.php
/api/endpoint/text?name=worker  -> App\Api\Endpoint\Text          -> src/Api/Endpoint/Text.php
/api/endpoint/html?name=worker  -> App\Api\Endpoint\Html          -> src/Api/Endpoint/Html.php
```

规则：

1. 每段路径按 `-` 和 `_` 拆词，并转为 PascalCase 类名。
2. 第一段是职责类型：`query` 走 GET 查询，`action` 走 POST 动作，`endpoint` 走非标准响应。
3. 目录名对应命名空间，文件名对应最后的类名，二者必须一致。
4. 用全部路径段拼成类名，用 `class_exists()` 精确匹配；命中才分发。
5. 不做最长匹配，也不把路径段当参数：多一段、少一段都是 404。
6. 所有参数走查询串，通过 `$request->queryString()` 读取，例如 `?id=1`。
7. 类必须继承 `App\Api\BaseApi` 下的对应类型基类，且不能是抽象类，否则返回 500。
8. HTTP 方法由类型基类的 `$methods` 统一检测，子类不写方法判断。
9. 子目录可以任意深，`src/Api/Admin/User/List.php` 对应 `/api/admin/user/list`。

## 2. 先选对职责基类

- 查询：基类 `QueryApi`，GET，子类实现 `validate()`、`query()`；需要缓存时再覆盖 `cacheTables()`。
- 动作：基类 `ActionApi`，POST，子类实现 `validate()`、`execute()`。
- 管理员动作：基类 `AdminActionApi`，POST，子类实现 `validate()`、`execute()`、`checkAdminAccess()`。
- 用户动作：基类 `UserActionApi`，POST，子类实现 `validate()`、`execute()`、`checkUserAccess()`。
- 非标准响应：基类 `EndpointApi`，GET，子类声明 `$contentType`，实现 `validate()`、`execute()`（返回正文字符串）。

- 查询类不要自己声明 `$methods`，`QueryApi` 已固定为 GET。
- 动作类不要自己声明 `$methods`，`ActionApi` 已固定为 POST。
- 角色动作分别继承各自基类，不在同一个类里用 `if` 判断是不是管理员。
- 查询类默认不缓存；需要缓存时覆盖 `cacheTables()` 并返回本接口读取的表名，缓存键由基类统一计算，详见 `docs/04-Redis缓存与失效通知.md`。单条主键查询直接查库更快，不要覆盖它。
- 接口默认不限流；需要防刷的类自己声明 `$rateLimitMax` / `$rateLimitWindow`（见 `docs/06-运维横切项.md`），阈值不进全局配置。
- 基类 `handle()` 是 `final`，只编排流程，子类不要重写。
- 参数错误、无权限、资源不存在等预期错误一律抛 `HttpException`；不要返回
  `Response::error()`。`Router` 会捕获并转成统一错误 JSON，其它异常由 `Application` 兜底为 500。

## 3. 示例一：查询用户资料

`GET /api/query/user/profile?id=1` 对应
`src/Api/Query/User/Profile.php`。

```php
<?php
declare( strict_types=1 );

namespace App\Api\Query\User;

use App\Api\QueryApi;
use App\Http\HttpException;
use App\Http\Request;

final class Profile extends QueryApi {
	/** @var array<int, string> */
	private const COLUMNS = array(
		'ID',
		'user_login',
		'user_nicename',
		'user_email',
		'user_url',
		'user_registered',
		'display_name',
	);

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function validate( Request $request ): array {
		$id = $request->queryString( 'id' );

		if ( $id === null || $id === '' || ! ctype_digit( $id ) || (int) $id < 1 ) {
			throw HttpException::badRequest( 'invalid_user_id', '用户 ID 必须为正整数' );
		}

		return array( 'id' => (int) $id );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function query( array $input ): array {
		$user = $this->database->connection()->get(
			'users',
			static::COLUMNS,
			array( 'ID' => (int) $input['id'] )
		);

		if ( ! is_array( $user ) || $user === array() ) {
			throw HttpException::notFound( 'user_not_found', '指定的用户不存在' );
		}

		return $user;
	}
}
```

要点：

- 本例按主键查单条，不覆盖 `cacheTables()`，因此不走缓存，响应的 `meta.cache` 为 `skipped`。
- 需要缓存的查询类（如列表接口）覆盖 `cacheTables()` 并返回逻辑表名，例如 `array( 'users' )`；不写表名前缀，不靠类名猜。
- 缓存有效期默认取全局配置；该接口需要不同时长时再覆盖 `cacheTtl()` 返回秒数，详见 `docs/04-Redis缓存与失效通知.md`。
- `validate()` 只校验查询串参数，不查数据库；失败抛 `HttpException::badRequest()`。
- `query()` 只查数据，不重复校验；查不到抛 `HttpException::notFound()`。
- 表名写 `'users'`，Medoo 会自动补成 `wp_users`。
- 字段用 `COLUMNS` 白名单，绝不能返回 `user_pass` 或 `user_activation_key`。
- 如果需要 `wp_usermeta` 字段，应按 `user_id` 批量查询后合并，不要在循环里逐条查。

## 4. 示例二：动作接口

`POST /api/action/auth/login` 对应 `src/Api/Action/Auth/Login.php`。
该示例从请求体取参、校验后换取令牌，是 Action 类型的真实例子。

```php
<?php
declare( strict_types=1 );

namespace App\Api\Action\Auth;

use App\Api\ActionApi;
use App\WP\Auth;
use App\Http\HttpException;
use App\Http\Request;

final class Login extends ActionApi {
	// 登录是暴力破解的主要目标，限流阈值写在接口自身，不进全局配置。
	protected int $rateLimitMax    = 10;
	protected int $rateLimitWindow = 60;

	#[\Override]
	protected function validate( Request $request ): array {
		$login    = $request->body( 'username' );
		$password = $request->body( 'password' );

		if ( $login === null || $login === '' || $password === null || $password === '' ) {
			throw HttpException::badRequest( 'invalid_credentials_input', 'username 与 password 不能为空' );
		}

		return array(
			'username' => $login,
			'password' => $password,
		);
	}

	#[\Override]
	protected function execute( array $input ): array {
		$token = Auth::login(
			$this->database,
			(string) $input['username'],
			(string) $input['password']
		);

		if ( $token === null ) {
			throw HttpException::unauthorized( 'invalid_credentials', '用户名或密码错误' );
		}

		return array( 'token' => $token );
	}
}
```

要点：

- 动作接口继承 `ActionApi`，HTTP 方法自动固定为 POST。
- 参数从请求体读 `$request->body()`，不放在路径里。
- 真实写接口在 `execute()` 里通过 `$this->database` 操作 Medoo。
- 不要把权限判断塞进 `execute()`；需要鉴权时选对应的角色基类。
- 限流阈值按接口自身策略声明，默认不限流，详见 `docs/06-运维横切项.md`。
- 成功响应由基类统一包装为 `{"status": 200, "data": ..., "msg": "success"}`，子类不要自己 `Response::json()`。

## 5. 示例三：非标准响应（Endpoint）

`GET /api/endpoint/text?name=worker` 对应 `src/Api/Endpoint/Text.php`。
Endpoint 参考 wnd-frontend 的 `Wnd_Endpoint`：响应类型由子类声明，
`execute()` 返回正文，直接输出，不套 JSON 信封。

```php
<?php
declare( strict_types=1 );

namespace App\Api\Endpoint;

use App\Api\EndpointApi;
use App\Http\Request;

final class Text extends EndpointApi {
	protected string $contentType = 'text/plain; charset=utf-8';

	#[\Override]
	protected function validate( Request $request ): array {
		return array( 'name' => $request->queryString( 'name' ) ?? 'worker' );
	}

	#[\Override]
	protected function execute( array $input ): string {
		return 'Hello, ' . (string) $input['name'] . '!' . PHP_EOL;
	}
}
```

要点：

- 子类只声明 `$contentType` 与正文，`BaseApi::handle()` 的编排不变。
- `execute()` 必须返回字符串（文本、HTML、XML 或二进制），否则抛 `UnexpectedValueException`。
- `src/Api/Endpoint/Html.php` 只把 `$contentType` 改成 `text/html; charset=utf-8`，
  并对输出做 `htmlspecialchars()`，体现了“类型由子类定义”。
- 错误响应仍是统一 JSON：接口照常抛 `HttpException`，由 `Router` 转换。
- 请求统计不塞进正文，改以 `X-Meta-*` 响应头输出（如 `X-Meta-Duration`）。
- 二进制内容也走 `$contentType`，但不要带 `charset`。

## 6. 多参数查询：查询串与分页

所有参数都走查询串，路径只定位到类，
例如 `GET /api/query/posts?status=publish&page=2&per_page=20`。

`src/Api/Query/Posts.php` 省略关键部分：

```php
protected function validate( Request $request ): array {
	$filters    = $this->validateFilters( $request );
	$pagination = $this->validatePagination( $request );

	return array_merge( $filters, $pagination );
}

private function validateFilters( Request $request ): array {
	$status = $request->queryString( 'status', 'publish' );

	if ( ! in_array( $status, static::STATUSES, true ) ) {
		throw HttpException::badRequest( 'invalid_status', 'status 不在允许的范围内' );
	}

	// post_type / order / author 同样用白名单或正整数校验
	...
}

protected function query( array $input ): array {
	$where = array(
		'post_status' => $input['status'],
		'post_type'   => $input['post_type'],
	);

	$offset   = ( $input['page'] - 1 ) * $input['per_page'];
	$fetch    = $input['per_page'] + 1; // 多取一条判断 has_more，不查总数

	$where['ORDER'] = array( 'ID' => $input['order'] );
	$where['LIMIT'] = array( $offset, $fetch );

	$rows    = $this->database->connection()->select( 'posts', static::COLUMNS, $where );
	$hasMore = count( $rows ) > $input['per_page'];

	if ( $hasMore ) {
		array_pop( $rows );
	}

	return array(
		'items'    => $rows,
		'has_more' => $hasMore,
		'page'     => $input['page'],
		'per_page' => $input['per_page'],
	);
}
```

要点：

- `validate()` 只编排，筛选条件与分页各自拆成独立方法校验，成功时合并成
  规范化 `$input`；不查数据库。
- 查询串参数用 `queryString()` 读取，枚举字段用白名单，数字字段判断
  `ctype_digit()` 和范围；`per_page` 要设硬上限（示例为 100），防止一次拉全表。
- 不执行 `count()` 统计总数。多取一条（`per_page + 1`），超过 `per_page`
  就说明还有下一页，然后把多出的那条弹掉。全程只一次 SELECT。
- 客户端用 `has_more` 决定是否请求下一页；响应里没有 `total` 字段。
- 排序字段必须来自白名单，不能把用户输入直接拼进 `ORDER` 的列名。

## 7. 角色动作写法

管理员动作与投稿用户动作分别继承不同基类：

```php
use App\Api\AdminActionApi;
use App\Http\HttpException;
use App\Http\Request;

final class UpdateSite extends AdminActionApi {
	protected function checkAdminAccess(): void {
		// 在这里实现管理员鉴权，失败抛 HttpException::forbidden( ... )
	}

	protected function validate( Request $request ): array {
		return array();
	}

	protected function execute( array $input ): array {
		return array( 'updated' => true );
	}
}
```

- 用户动作改为继承 `UserActionApi`，实现 `checkUserAccess()`。
- 两个角色类型彼此独立，不在一个类里 `if ( $is_admin )` 分流。

## 8. 请求与响应示例

Query / Action 响应统一为 `{"status": ..., "data": ..., "msg": ...}`，错误时额外带 `error` 对象，
`status` 与 HTTP 状态码一致。Endpoint 响应由子类声明 Content-Type 并直接输出正文，不套该结构；
但它的错误响应仍统一为 JSON。

查询成功：

```text
GET /api/query/user/profile?id=1
```

```json
{"status": 200, "data": {"ID": 1, "user_login": "admin", "display_name": "店小二", "user_email": "admin@example.com"}, "msg": "success"}
```

列表查询：

```text
GET /api/query/posts?status=publish&page=1&per_page=20
```

```json
{"status": 200, "data": {"items": [ ... ], "has_more": true, "page": 1, "per_page": 20}, "msg": "success"}
```

动作成功：

```text
POST /api/action/auth/login
```

```json
{"status": 200, "data": {"token": "..."}, "msg": "success"}
```

失败：

```json
{"status": 404, "data": null, "msg": "指定的用户不存在", "error": {"code": "user_not_found", "message": "指定的用户不存在"}}
```

Endpoint 响应没有 JSON 信封：

```text
GET /api/endpoint/text?name=worker
```

```text
Hello, worker!
```

响应头为 `Content-Type: text/plain; charset=utf-8`，统计信息在 `X-Meta-Duration`。
HTML 示例 `/api/endpoint/html?name=worker` 同理，只是 `Content-Type` 换成 `text/html; charset=utf-8`。

方法不允许（`GET /api/action/auth/login`）：405，`Allow: POST`。

路径不匹配（`GET /api/query/post/1`、`GET /api/query/posts/listing555`）：
404 `endpoint_not_found`（错误码沿用对外契约，不随内部类名调整）。路径里不传参数，参数一律放查询串。

## 9. 编码约定

1. 所有新 PHP 文件第一行之后写 `declare( strict_types=1 );`。
2. 查询类继承 `App\Api\QueryApi`，实现 `validate()` 与 `query()`；需要缓存时再覆盖 `cacheTables()`。
3. 动作类继承 `App\Api\ActionApi`，实现 `validate()` 与 `execute()`。
4. 非标准响应类继承 `App\Api\EndpointApi`，声明 `$contentType`，实现 `validate()` 与 `execute()`（返回正文字符串）。
5. `validate()` 签名：`protected function validate( Request $request ): array`。
6. `query()` 返回 `array`；`execute()` 返回 `mixed`（Endpoint 实现通常返回 `string`）。
7. 预期错误抛 `HttpException`（如 `badRequest()` / `notFound()` / `forbidden()`），不要返回 `Response::error()`。
8. 不要重写 `final handle()`，也不要在子类里重复声明 `$methods`；要改响应格式时覆盖 `respond()`。
9. 行首缩进使用真实 Tab，不用空格；花括号写在同行，不换行。
10. 括号内侧保留空格，例如 `if ( $foo ) {`、`new Medoo( array( ... ) )`。
11. 数组统一使用 `array()` 长语法；多个带键数组项要按 `=>` 真正对齐。
12. 连续赋值的 `=` 也要按列对齐，例如 `$host     = ...;`。
13. 方法参数、返回值、类属性都要写类型；不要写无类型的 `private $foo`。
14. 类属性在类体显式声明并在构造函数内赋值，不用构造函数属性提升。
15. 类内静态调用使用 `static::`，例如 `static::COLUMNS`。需要缓存的查询类只声明 `cacheTables()`，需要不同时长时再声明 `cacheTtl()`，不要自己读写 Redis。
16. 一个请求尽量一条主查询；不要先拉全量再在 PHP 中过滤。列表分页用多取一条判断 `has_more`，不执行 `count()`。
17. 错误码用小写下划线；HTTP 状态码保持语义准确，不用 200 包一切错误。
18. 不要在处理器里 `echo` / `var_dump`，所有输出都通过 `Response` 返回。
19. 不要修改 `$_SESSION` 等全局状态；worker 模式下请求之间会共享进程内存。
20. 子目录名、文件名要与预期 URL 路径段一一对应，不要依赖大小写混写。

## 10. 常见改动位置

- 改数据库地址 / 账号 / 前缀：直接改本地 `config.php`（从 `config-simple.php` 复制而来）；密码只写本地文件，不进模板
- 改某个接口返回的字段：对应接口类的 `COLUMNS` 常量
- 改参数校验规则：对应接口类的 `validate()` 方法
- 改查询逻辑：查询类的 `query()` 方法
- 改查询缓存依赖的表：需要缓存的查询类的 `cacheTables()`；缓存键与代际规则在 `src/Cache/`
- 改某个接口的缓存时长：该查询类的 `cacheTtl()`；全局默认值在 `config.php` 的 `redis.ttl`
- 改缓存失效入口：`src/Cache/Invalidator.php` 的 `invalidate()` 方法
- 改写入或其它处理：动作类的 `execute()` 方法
- 改非标准响应的类型或正文：`src/Api/Endpoint/` 子类的 `$contentType` 与 `execute()`；公共行为在 `src/Api/EndpointApi.php`
- 改响应组装规则：`src/Api/BaseApi.php` 的 `respond()` 方法
- 改权限校验：角色基类的 `checkAdminAccess()` / `checkUserAccess()`
- 新增 / 调整接口路径：新建或重命名 `src/Api/` 下的类文件，含子目录
- 改方法检测或 405 响应：`src/Api/BaseApi.php` 的 `checkMethod()` 方法
- 改某个接口的限流阈值：该接口类的 `$rateLimitMax` / `$rateLimitWindow`；计数逻辑在 `src/Cache/RateLimiter.php`
- 改跨域响应头：`src/Http/Cors.php`（默认允许任意 Origin，无配置项）
- 改日志目录或慢查询阈值：`src/Logging/Logger.php` 的 `DIR` / `SLOW_QUERY_MS` 常量
- 改 PHP 错误 / 异常 / 致命错误的接管方式：`src/Logging/ErrorHandler.php`
- 改健康检查探测项：`src/Health/Probe.php` 与 `src/Api/Query/Health.php`，详见 `docs/06-运维横切项.md`
- 改预期错误的状态码 / 错误码 / 响应头：`src/Http/HttpException.php` 的静态工厂
- 改 `HttpException` 到错误 JSON 的转换：`src/Router.php` 的 `httpError()` 方法
- 改全局 500 错误提示文案：`src/Application.php` 的 `handle()` 方法
- 改响应头或错误 JSON 结构：`src/Http/Response.php`
- 改类名映射规则：`src/Router.php` 的 `findApi()` / `buildClass()` / `normalizeSegment()` 方法

## 11. 验证方式

语法检查：

```bash
/opt/homebrew/Cellar/php/8.6.0/bin/php -l src/Api/Query/User/Profile.php
/opt/homebrew/Cellar/php/8.6.0/bin/php -l src/Api/Query/Health.php
/opt/homebrew/Cellar/php/8.6.0/bin/php -l src/Api/BaseApi.php
```

CLI 模拟请求：CLI 下 PHP 不会自动填充 `$_GET`，需要手动 `parse_str` 才能传查询串参数：

```bash
/opt/homebrew/Cellar/php/8.6.0/bin/php -r '
  require "bootstrap.php";
  $_SERVER["REQUEST_METHOD"] = "GET";
  $_SERVER["REQUEST_URI"] = "/api/query/user/profile?id=1";
  parse_str(parse_url($_SERVER["REQUEST_URI"], PHP_URL_QUERY), $_GET);
  App\Application::create()->handle();
'
```

CLI 模拟动作请求：

```bash
/opt/homebrew/Cellar/php/8.6.0/bin/php -r '
  require "bootstrap.php";
  $_SERVER["REQUEST_METHOD"] = "POST";
  $_SERVER["REQUEST_URI"] = "/api/action/auth/login";
  $_POST = array("username" => "admin", "password" => "secret");
  App\Application::create()->handle();
'
```

启动 HTTP 服务后也可以用 curl：

```bash
curl -i 'http://127.0.0.1:8080/api/query/user/profile?id=1'
curl -i 'http://127.0.0.1:8080/api/query/posts?per_page=2&page=1'
curl -i -X POST 'http://127.0.0.1:8080/api/action/auth/login' -H 'Content-Type: application/json' -d '{"username":"admin","password":"secret"}'
curl -i 'http://127.0.0.1:8080/api/endpoint/text?name=hello'
curl -i 'http://127.0.0.1:8080/api/endpoint/html?name=hello'
```

需要重点检查：

- JSON 接口的 `Content-Type` 是否为 `application/json; charset=utf-8`
- Endpoint 的 `Content-Type` 是否与子类声明一致，正文是否没有 JSON 信封
- Endpoint 的统计是否在 `X-Meta-*` 响应头中，而不是塞进正文
- 成功与失败是否都有 `status`、`data`、`msg` 三个顶层字段
- 成功时 `status` 是否为 200、`msg` 是否为 `success`；失败时 `status` 是否与 HTTP 状态码一致、`data` 是否为 `null`
- 失败响应是否额外有 `error.code` 和 `error.message`
- 第一层类型路径是否命中正确基类，方法限制是否正确
- 不允许的方法是否返回 405，且 `Allow` 头与类型基类的 `$methods` 一致
- 多余路径段是否返回 404，例如 `/api/query/post/1`、`/api/query/posts/listing555`
- 响应中是否意外包含 `user_pass` 等敏感字段
- `meta.cache` 是否为 `hit` / `miss` / `skipped` / `none` / `off` / `unavailable` 之一，连续查询是否从 `miss` 变为 `hit`

## 12. 上线前检查

1. 确认部署目录已存在 `config.php`（由 `config-simple.php` 复制而来）且必填项已填写；缺失或未填会在启动时以纯文本报错并终止。确认 `config.php` 已被 `.gitignore` 排除，不会随代码发布。
2. 确认生产环境的 `config.php` 已填写本环境的数据库密码，没有沿用演示值。
3. 确认 `config.php` 的 `app.debug` 为 `false`，避免异常信息直接返回给客户端。
4. 确认接口只查询必要字段，没有暴露 `user_pass`、`user_activation_key` 等内容。
5. 确认公开接口是否真的需要返回 `user_email`。
6. 确认动作接口的写操作有必要的鉴权，且走的是对应角色基类。
7. 确认新增子目录的类名与路径段一致，避免大小写或连字符转换后对不上。
8. 修改 PHP 文件后重启 FrankenPHP worker，否则常驻进程仍使用旧代码。
9. 列表接口确认 `per_page` 有硬上限、`has_more` 判断正确，且没有 `count()` 查询。
10. 如启用 Redis 缓存，确认 `config.php` 的 `redis.enabled` 为 `true` 且连接参数正确；未启用时接口应正常降级为 `off`，连接失败时为 `unavailable`。
11. 确认需要缓存的查询类已覆盖 `cacheTables()` 且表名不含 `wp_` 前缀；单条查询不应覆盖它。
