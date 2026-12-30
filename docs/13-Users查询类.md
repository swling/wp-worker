# Users 查询类与接口

`UsersQuery` 参考 WP_User_Query 做精简，直接查 WordPress users 表，不加载 WP 核心。它复用 `docs/12` 的 `AbstractQuery` 编排与 meta_query / date_query / orderby 条件类，只提供 users 专属部分。

## 1. 类与职责

- `src/DB/Query/UsersQuery.php`：编排类，提供 users 绑定、钩子名、默认参数与输出列白名单。
- `src/DB/Query/UsersFieldQuery.php`：users 表字段条件，如主键、包含排除、登录名、邮箱、显示名与搜索。
- `src/DB/Loader/UserDataLoader.php`：结果集的 usermeta 批量预取与按 user_id 读取 meta；meta 链路委托共用的 `MetaDataLoader`。
- `src/Api/Query/UsersQueryParamsParser.php`：GET 查询串到查询参数的转换器。

排序、分页、SQL 拼装、meta_query / date_query 由 `AbstractQuery` 统一处理；表、主键、外键与字段白名单由 `UsersQuery::makeBindings()` 注入。

## 2. 用法

```php
$query = new App\DB\Query\UsersQuery();
$users = $query->query( array(
	'include'        => array( 2, 3 ),
	'orderby'        => 'user_registered',
	'order'          => 'ASC',
	'posts_per_page' => 10,
	'paged'          => 1,
) );
```

字段参数：`p`、`include`、`exclude` 接受整数或整数数组；`user_login`、`user_nicename`、`user_email`、`display_name` 接受字符串或字符串数组；`s` 对登录名、邮箱、显示名做 LIKE 匹配，通配符会被转义。

排序 `orderby` 支持 `ID`、`user_login`、`user_nicename`、`user_email`、`user_registered`、`display_name`，`order` 只接受 `ASC` / `DESC`，默认 `ID DESC`。与 posts 一致，`$_GET` 的 `orderby` 由 `UsersQueryParamsParser` 做枚举校验，查询类信任内部调用方、允许完整表达式。分页参数与 posts 一致：`posts_per_page` 默认 10，-1 不限制，`paged` 从 1 起，传 `offset` 时忽略 `paged`。

## 3. 输出列白名单

users 表含 `user_pass`、`user_activation_key` 等敏感列。`UsersQuery` 覆盖 `AbstractQuery::selectColumns()`，只 SELECT 以下列，不落地到结果行：

ID、user_login、user_nicename、user_email、user_url、user_registered、display_name

`AbstractQuery::selectColumns()` 默认返回 `表.*`，posts 与 users 已各自收窄，新增查询其他敏感表时按此方式覆盖。

## 4. 查询参数与 SQL 钩子

最终参数存为基类的 `$args` 属性，下游各环节直接读取。默认值合并后先由基类 `parseArgs()` 原地规整，再过前置钩子；users 未覆写，需要归一自己的参数时覆写它并直接改 `$this->args`，见 `docs/12` 第 3 节。

四个过滤器与 posts 同名规则：

- `wkr_users_pre_query`：合并默认参数后、执行前过滤查询参数，回调只收 `array $args` 并返回最终数组。
- `wkr_users_clauses`：过滤 `array( join, where, groupby, orderby, limit )`。
- `wkr_users_request`：过滤最终 SELECT 全文。
- `wkr_users_results`：查询执行后过滤结果行；返回后再按最终参数里的开关批量预取 meta。

后三个回调的第二个参数为查询参数，需要 `acceptedArgs=2`；前置钩子的用法见 `docs/12` 第 3 节。

## 5. meta_query 与 date_query

meta_query 走 usermeta 表，外键 `user_id`，用 EXISTS 子查询，运算符与 posts 相同，见 `docs/12` 第 5 节。date_query 的 `column` 只支持 `user_registered`，默认取它。

## 6. meta 批量预取

`UsersQuery` 在结果钩子返回后调用 `UserDataLoader::prime()`：一条 IN 查询取回整批 usermeta，按 user_id 分组写进 ObjectCache，100 个 ID 为一块。持久后端启用且 `cache.ttl` 为正时同时写持久层，命中缓存的 ID 不再查库，写库后由 `Rows` 按对象 ID 精确失效。

`update_user_meta_cache` 默认 `true`；关闭即跳过预取，读取端按 user 单查回填。预取用的缓存组名是 `UserMeta::CACHE_GROUP`（`wkr_user_meta`），`get_user_meta()` 走共用的 `MetaDataLoader::meta()` 读同一份按对象 ID 组织的缓存，列表预热过的 ID 在模板里读全局函数直接命中。meta 是否对外输出与预取无关，由白名单决定，见第 8 节。

## 7. GET 参数转换

`UsersQueryParamsParser::parse()` 把查询串转成查询参数，字段形态与合规校验都在这里完成，接口层只把 `InvalidArgumentException` 转成 400：

- 短别名：`search`→`s`、`pages` / `page`→`paged`、`number` / `per_page`→`posts_per_page`。
- 前缀：`_user_{field}` 映射 users 字段，`_meta_{key}` 映射等值或存在性条款（值 `exists` / `not_exists` 转 `EXISTS` / `NOT EXISTS`）。
- 白名单键透传：`p`、`include`（逗号分隔转整数数组）、`exclude`、`orderby`、`order`、`offset`，以及 `meta_query` / `date_query`（支持 JSON）。
- `order` 走枚举校验，`orderby` 走字段枚举校验（仅限上面列出的排序字段），`page` / `per_page` 必须为正整数且 `per_page` 不超过 100；白名单之外的键忽略。

users 没有 post 的状态与分类概念，因此不提供 `status`、`_term_` 与 `tax_query`。

## 8. 接口接入

`GET /api/query/users` 已接入：`validate()` 只调转换器，`query()` 调 `UsersQuery` 并给结果行挂上 `meta`。仅管理员可读（匿名 401、非管理员 403）。对外返回 `items` / `has_more` / `page` / `per_page`，多取一条判断 `has_more`，显式传 `offset` 避免翻页偏移被放大。列表缓存依赖 users / usermeta 表。

底层 loader 返回全量 usermeta，不做对外收窄。只有 `Users` 接口在 `query()` 里按 `wkr_users_public_meta` filter 收窄结果行的 `meta`：默认一个都不公开，要放行某些键就在 `default-hooks.php` 注册该 filter 返回 meta_key 数组，如 `array( 'locale' )`。内部读取不受该 filter 限制。`meta` 的形态是 `meta_key => 值列表`，白名单为空时接口的 `meta` 为空数组。

```json
{"ID": 7, "user_login": "alice", "meta": {"locale": ["zh_CN"]}}
```

真机示例：

```text
GET /api/query/users?search=alice&number=10
GET /api/query/users?_meta_locale=zh_CN&orderby=user_registered&order=ASC
GET /api/query/users?date_query=[{"after":"2026-01-01 00:00:00"}]
```

## 9. 代码位置与测试

实现位于 `src/DB/Query/` 与 `src/Api/Query/Users.php`。回归测试 `tests/11-UsersQueryTest.php` 覆盖字段条件、搜索、meta_query / date_query、输出列白名单、批量预取开关、参数转换与接口端到端。运行方式见 `docs/00-文档导航.md`。
