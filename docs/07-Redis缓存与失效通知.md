# Redis 查询缓存与失效方法

本项目为查询类 API 与前端归档 / 首页列表提供可选的 Redis 缓存，并对外暴露一个本地 PHP 失效方法。
查询缓存只加速列表查询（公开列表接口、前台归档与首页）；单条主键查询不走查询缓存（行级精确持久缓存见第 7 节）。
缓存什么时候失效由调用方决定，本项目不监听 WordPress 钩子，也不提供 HTTP 通知接口。
业务代码不直接访问 Redis：对象缓存、查询缓存、限流与健康探测统一经 `CacheBackendFactory` 取后端，
默认实现为 RedisBackend。

## 1. 启用方式

在 `config.php` 的 `cache` 段填写通用参数：

- `enabled`：是否启用持久化缓存，本地设为 `true`，模板默认 `false`。
- `prefix`：键前缀，默认 `wkr:`；实际键名还会追加数据库标识派生的盐。
- `ttl`：基础生存时间（秒），默认 `300`；设为 `0` 或负数时关闭持久化缓存（查询缓存与对象缓存的持久层都不读写，直接查库）。

Redis 连接参数不在配置里：默认 `127.0.0.1:6379`、空密码、0 号库，写在
`src/Cache/Backend/RedisConnection.php` 的 `DEFAULT_PARAMS` 中。少数环境需要非默认值时，
在 `default-hooks.php` 挂 `wkr_redis_connection_params`：第一参数是默认参数数组，
第二参数是当前 `Config`（`acceptedArgs=2`），返回最终参数；返回非数组时沿用默认值。
覆盖值参与连接标识计算，因此不同参数会各持一条连接。

改完配置或钩子需重启 worker 才生效。未启用、TTL 非正或 Redis 不可用时，查询接口与前台页面照常查库，
只是不走缓存；接口的 `meta.query_cache` 与 `meta.object_cache.status` 共用 `off`（未启用、扩展缺失或 TTL 非正）
或 `degraded`（连接失败）。
本地具体配置不写入版本库。

## 2. 缓存键规则

键由 `src/Cache/GenerationKeys.php` 统一生成，读写双方共用，避免格式漂移：

- 表级代际键：`前缀 + gen:table:表名`。
- 查询缓存键：`前缀 + q: + sha256(类名 + 规范化参数 + 代际值)`。

参数先做 `ksort()` 再 JSON 编码，因此查询串顺序不影响缓存键。参与键的是查询类的**最终参数**：
调用方先跑 `resolveArgs()`（合并默认值、规整、过 `pre_query`），再用返回的参数算键，
loader 用同一份参数执行。因此 `pre_query` 对参数的改写——包括读取 `$_GET` 等请求状态做的收窄——
自动进键，不同筛选不会命中同一份结果。代价是命中缓存时仍会跑一次 `pre_query` 以确定键，
但只执行这一个钩子，不查库、不跑 `results`、不做预热。
需要缓存的查询类通过覆盖 `cacheTables()` 显式声明依赖的表名，表名不带 `wp_` 前缀；
不声明则默认返回空数组，该接口不走查询缓存。该层按表代际失效、命中需两次 Redis 往返，
且该表任何写入都会使全部条目失效，因此只用于列表等较重查询；单条身份等值读改用第 7 节的行级精确持久缓存。

依赖表按"缓存条目实际含什么"声明：

- **公开列表接口**（`QueryApi` 的 `Posts` / `Users`）：`query()` 后由 `attachRelatedData()`
  经 `PostDataLoader::attach()` 在同一遍循环里挂上 meta / term 并补缩略图 URL 与浏览量，缓存
  条目含这些快照，所以恒声明主表加 postmeta / term 三表（Users 为 users + usermeta），`Posts`
  另加 wnd_attachments（缩略图不允许滞后）；不按本次筛选或预热开关收窄，否则快照过期会漏失效。
  wnd_analyses 刻意不列入，浏览量短暂滞后可接受。
- **前台首页与归档**（`ContentResolver`）：列表行同样经一次 `attachRelatedData()` 补上 meta /
  term / 缩略图 / 浏览量快照供模板展示，因此与公开列表接口一样恒依赖 posts + postmeta + term
  三表加 wnd_attachments，不按本次筛选收窄；wnd_analyses 不列入。

读取缓存时先 `MGET` 代际键，再 `GET` 缓存正文。单次查询要两次 Redis 往返，
因此只对数据库成本明显高于这两次往返的查询启用缓存。

## 3. 读取流程

接口的缓存逻辑包在 `QueryApi::execute()` 这个 `final` 模板方法里，顺序是：

1. `checkMethod()`：HTTP 方法检测。
2. `checkAccess()`：权限检测。
3. `validate()`：参数校验，失败抛 `HttpException`。
4. `execute()`：`cacheTables()` 为空时直接查库；否则先调 `resolveQueryArgs()` 跑完
   `pre_query` 拿最终参数算键，命中直接返回，未命中则用这份参数查库并回填。
5. `respond()`：组装响应。

列表接口的 `resolveQueryArgs()` 覆盖默认实现：拼出查询参数后调用查询类 `resolveArgs()`，
`query()` 再用 `queryResolved()` 执行这份参数，保证键与查询同源。两者用实例字段传递最终参数，
不改 `query()` 签名，主题等外部子类按单参数实现即可。

前台归档与首页走 `ContentResolver::getPostsForTerm()` / `getPostsForHome()`：拼出查询参数后先
`resolveArgs()` 拿最终参数，用它算键（`method` 仅隔离归档与首页入口），命中直接把含 meta /
terms 与缩略图 / 浏览量快照的结果交给模板，未命中才执行 `queryResolved()` 与
`attachRelatedData()` 并回填。详情页单条查询不走查询缓存。

只有成功返回的数组会被缓存。查不到资源时抛出的 `HttpException` 不写入缓存，
下次请求仍会重新查库。`meta.query_cache` 与 `meta.object_cache.status` 共用同一套层状态口径，
`meta.query_cache` 再以请求级结果补充 `none` / `skipped` / `hit` / `miss`：

- `off`：持久层关闭（`cache.enabled` 为 `false`、phpredis 扩展缺失或全局 `cache.ttl` 非正数），两个缓存层一致。
- `degraded`：Redis 已启用但连不上或读写失败，会记错误日志，两个缓存层一致。
- `skipped`：持久层可用但本接口不缓存（`cacheTables()` 为空或接口级 `cacheTtl()` 非正数），仅查询缓存有。
- `none`：本请求未走查询缓存层（Action、Endpoint、单条查询接口、健康检查、详情页、错误响应），仅查询缓存有。
- `hit`：命中缓存，直接返回正文；`miss`：未命中，查库并回填。仅查询缓存有。

`meta.object_cache.status` 的 `active` 表示持久层可用，对应查询缓存的 `hit` / `miss` 结果；
Row / Rows 走 ObjectCache 的命中情况另见 `meta.object_cache`。

TTL 为基础值加 ±10% 随机抖动，避免大量键同时过期。旧缓存键不主动删除，
等 TTL 到期自然回收。

基础值默认取 `config.php` 的 `cache.ttl`。某个查询类的数据更新频率与其它接口
不同时，可覆盖 `QueryApi::cacheTtl()` 返回自己的秒数：

```php
#[\Override]
protected function cacheTtl(): ?int {
	return 60;
}
```

返回 `null`（基类默认）表示使用全局值，返回 `0` 或负数则关闭该接口的缓存，
即使它声明了 `cacheTables()` 也直接查库，不会读到之前写入的旧值；此时 `meta.query_cache` 为 `skipped`
（仅本接口关闭），区别于全局 `cache.ttl` 非正时的 `off`（整个持久层关闭，接口级正值也不能覆盖）。
TTL 不参与缓存键计算，因此调整后旧缓存按原值自然过期、新写入用新值，
不会让该类缓存整体失效；不需要缓存的单条查询无需覆盖 `cacheTtl()`。

## 4. 对外失效方法

```php
\App\Cache\Invalidator::invalidate( string $table ): void
```

调用方只需 include 项目根目录的 `bootstrap.php`，无需构造 `Application`：

```php
require '/path/to/wp-worker/bootstrap.php';

\App\Cache\Invalidator::invalidate( 'posts' );
```

方法行为：

- 表名只做 `trim()`，空字符串抛 `InvalidArgumentException`；不设表名白名单，
  不校验表名格式，也不按表名做语义映射。
- 递增 `gen:table:表名`，使依赖代际的查询缓存与多行结果缓存失效；同时按 `row:表名`
  前缀清空该表行级精确缓存，避免外部改库后残留旧行。
- 项目内 `Row` 写库走 `Invalidator::incrementTableGeneration()` 只递增代际，
  行级精确缓存仍由 `RowObjectCache` 按身份键逐条删除，避免每次单行写都扫描整组，见第 7 节。
- 每次调用通过后端递增代际键，独立 PHP 进程退出时连接自然释放。
- 写入失败时只记录错误日志，不中断调用方流程；本请求跳过该表多行结果缓存，旧缓存靠 TTL 过期。

这是一种失效（invalidation）方法，不是主动回填。下一次查询发现代际变化后
自然 miss，重新查库并写入新缓存。重复调用只会多造成几次 miss，不会破坏数据。

调用方在表内容发生任何变动时调用即可，例如编辑一篇文章或批量导入后传 `posts`。

## 5. worker 模式注意

- `wkr_redis_connection_params` 每请求随配置注入执行，第二参数为当前 `Config`，可按域名覆盖连接参数；参数变化会换连接。
- `QueryCache` 由 `QueryApi` 与 `ContentResolver` 在执行列表查询时按实例懒创建，不参与 `Application` 装配；各入口经 `CacheBackendFactory::current()` 取同一后端，默认 Redis 实现共用一条连接，懒加载后不在每请求重建。
- `Application::handle()` 每请求通过 `RequestState::reset()` 调 `QueryCache::resetStats()` 与 `ObjectCache::resetRuntime()`，分别重置 `meta.query_cache` 与 `meta.object_cache`，不重置连接；`buildMeta()` 通过两者的静态 `meta()` 读取，对外契约不变。
- Redis 连接与读取超时均为 0.2 秒。异常时本次请求绕过缓存直查数据库，故障连接由后端实现丢弃供下次重建。
- `Invalidator` 通过同一后端递增代际键，适合由本机其它 PHP 进程调用。
- 修改配置或业务 PHP 文件后需要重启 worker 才生效。

## 6. 对象缓存与可替换的持久化后端

`wp_cache_*` 系列函数由 `ObjectCache` 提供请求内缓存：同一请求内重复读同一个键只访问持久化后端一次，`set` / `delete` 同步更新，读己之写立即可见。`Application::handle()` 每请求调用 `ObjectCache::resetRuntime()` 清空，worker 下不跨请求残留；写库后的失效由调用方精确 `delete` / `flushGroup` 完成，不再整表清空 runtime。对象缓存的失效分主动与被动两类：主动为按身份删键、按组清空与代际 INCR 后旧键不再命中；被动为所有缓存正文写入带 TTL、到期由后端自动回收（代际键是常驻计数器，不设 TTL），因此并非所有失效都由写库触发。

持久化部分由 `CacheBackend` 接口定义，`ObjectCache` 只依赖该接口，不感知具体存储。默认实现是 `RedisBackend`，由 `CacheBackendFactory::current()` 按配置选择；后端不可用时退化为只读写请求内缓存，不抛异常。一旦任一后端操作抛异常，本请求立即降级为仅请求内缓存（`ObjectCache::$degraded`），失效失败的键不会被后续读从后端回灌，避免 L1 与后端分裂；该标记随 `resetRuntime()` 清空，下一请求重新尝试后端，故障期间残留的旧正文由 TTL 兜底。批量写 `setMultiple()` 返回 false 时表示 pipeline 部分失败，不回填请求内缓存、也不谎报成功。要换成其它内存缓存，实现 `CacheBackend` 并调用 `CacheBackendFactory::setBackend()` 注入即可，全局函数与调用方不用改。缓存键前缀由 `CacheBackendFactory::prefix()` 统一提供，请求内缓存在后端未启用时同样依赖它。

`wp_cache_get()` 的 `$force` 传 `true` 可跳过请求内缓存直读后端并刷新它；批量读 `wp_cache_get_multiple()` 不绕过。`wp_cache_flush_runtime()` 只清请求内缓存，不删除持久化值。写入未指定过期秒数或传非正数时统一取 `cache.ttl`，所有写入经 `ObjectCache::getTtlWithJitter()` 加 ±10% 抖动打散过期时间，不写永不过期键；持久层关闭时 `wp_cache_incr` / `wp_cache_decr` 只增减请求内整数。

`ObjectCache::setRuntime()` / `getRuntime()` 只读写请求内数组，完全不访问持久化后端，供 `Invalidator` 的表代际缓存使用；生命周期与 `wp_cache_*` 的 runtime 相同。`MetaDataLoader` 按对象 ID 读写持久层，写库成功后由 `Rows` 按对象 ID 精确删除对应组键（无法定位对象 ID 时整组清空兜底）；`PostTermLoader` 的缓存组名附 `term_relationships` / `term_taxonomy` / `terms` 三表代际，任一表写入即自然失效；`AttachmentLoader` 与 `AnalysisLoader` 复用 `Row` 的行级精确缓存，批量预取经 `Row::primeRowsByIds()` 先读已缓存行、只查未命中 ID 并填充分离的行级键。四者在后端启用且 `cache.ttl` 为正时均落持久层，TTL 非正时由 `ObjectCache` 统一退化为请求内缓存。

`QueryCache::$meta` 仍是静态属性：Application 不持有 QueryCache 实例，只能靠静态入口读写 `meta.query_cache`，由每请求 `resetStats()` 重置。当前同步 worker 下不会串请求；若改为协程 / 异步 worker，必须改成请求级实例状态。

## 7. 行级精确持久缓存

行级精确缓存与多行结果缓存默认开启；少数表覆写 `$persistentRowCache` / `$persistentSelectCache` 关闭（如 `posts` 高频写且列表走 QueryCache、`Meta` 行身份不唯一）。行身份沿用主键与 `$uniqueKeys`。

启用后，主键与 `$uniqueKeys` 声明的身份等值全列读由 `RowObjectCache` 写入 `ObjectCache`（组 `row:表名`），写库前读旧行、写后按旧行与新行反推每个身份字段组合对应的全部缓存键并逐条删除。批量写无法定位旧行时整组清空兜底；`find()` / `select()` 始终查全列并缓存全列，`$columns` 只裁输出、不参与缓存键，非身份等值读不进本层。行级缓存的读写、写前旧行读取与写后失效全部收在 `RowObjectCache`，`Row` 只做声明与调用；一个身份对应多行、由 Loader 聚合成整组缓存的表（如 meta）继承 `Rows` 并组合 `Row`，组键失效由 `Rows` 负责；持久后端未启用时由 `ObjectCache` 用请求内缓存兜底。`Row::select()` 的多行结果缓存按表代际整体失效（`select:表名` 组），与 `QueryCache` 共用 `Invalidator::incrementTableGeneration()` 递增的代际；外部失效入口 `Invalidator::invalidate()` 在此基础上另清 `row:表名` 组。

只有字段组合真正唯一、且所有写库都经 `Row` 的表才开启；绕过 `Row` 直接改库不会触发精确删除，应调 `Invalidator::invalidate()` 清空该表行级缓存。继承 `Rows` 的表（如 meta）写库必须经 `Rows` 的 `insert()` / `update()` / `delete()` 及其业务方法，不得经 `->row` 的写方法，否则只清行级与 `select:` 缓存、漏掉按对象 ID 的组键；`->row` 只供读。

代价是单行写前要读旧行（优先复用行级缓存）、批量写需 SCAN 整组清空且清空失败时旧条目留待 TTL；TTL 取 `cache.ttl`，非正时由 `ObjectCache` 退化为请求内缓存兜底。性能对比可直接看 debug 模式的 `meta.queries` 与 `meta.duration`。

单次低并发下，主键或索引命中的数据库查询延迟并不输 Redis；但高并发吞吐的瓶颈在 MySQL 连接、SQL 解析与引擎竞争，热行命中精确层只需一次 Redis GET。实测单个 id 查 `posts`（`/api/query/post?id=1`）：开启精确层并发约 4w，直查数据库约 3.5w。因此读多写少的热点表建议开启精确层；该层不计入 `meta.query_cache`（仍为 `skipped` / `none` / `off`），命中情况看 `meta.object_cache`。

## 8. 验证方式

自动化回归：`php tests/run.php`（已加载 phpredis 扩展时用 `php -n tests/run.php`）。
测试不需要数据库和真实 Redis，覆盖跨域名缓存隔离、代际失效、失败降级与失效方法行为。

启用缓存后连续请求列表接口 `/api/query/posts`，观察 `meta.query_cache`：

```text
第一次：miss
第二次：hit
```

单条接口 `/api/query/post?id=1` 的 `meta.query_cache` 始终为 `none`（`QueryCache` 未介入）；若 `posts` 开启了行级精确持久缓存，该请求仍会读写精确层，可在 `meta.object_cache` 看到命中。

`meta.object_cache` 统计本次请求所有经 ObjectCache 的读写（含 Row 的 `row:表名` / `select:表名` 与 Rows 的身份组），字段为 `status`（active / off / degraded，层状态与 `meta.query_cache` 同口径）、`runtime`（请求内 L1 命中）、`backend`（持久层命中）、`miss`、`write`；debug 模式额外带 `groups`，按缓存组列出同样四项明细，便于定位具体哪张表或哪个组命中。

前台归档 `/category/news` 与首页 `/` 的列表查询复用同一套缓存与失效机制，无需单独失效。

调用失效方法后再次请求列表接口：

```text
某次调用：\App\Cache\Invalidator::invalidate( 'posts' )
再次请求：miss
```

用 `redis-cli` 观察代际键：

```bash
redis-cli get wkr:gen:table:posts
redis-cli --scan --pattern 'wkr:q:*'
```

代际键每次失效递增；缓存正文键在代际变化后仍会保留到 TTL 到期，属正常现象。
用 `wkr_redis_connection_params` 把端口改成不可达值再请求，接口应正常返回且
`meta.query_cache` 为 `degraded`。
