# Posts 查询类

`PostsQuery` 参考 WP_Query 做精简，直接查 WordPress posts 表，不加载 WP 核心。
参数按职责分到独立类，新增一类条件只需在编排类里接入一次。

## 1. 职责划分

- `src/DB/Query/AbstractQuery.php`：编排基类，统一默认值合并、分页、SQL 拼装、钩子触发与 meta / date 条件收集。
- `src/DB/Query/PostsQuery.php`：posts 默认参数、posts 字段条件、tax_query、绑定、钩子名与输出列白名单。
- `src/DB/Query/PostsFieldQuery.php`：posts 表字段条件，如类型、状态、作者、父子关系、包含排除、搜索。
- `src/DB/Query/OrderQuery.php`：orderby / order，只校验排序方向与形态，字段合法性由请求参数层负责。
- `src/DB/Query/TaxQuery.php`：tax_query 参数，生成分类关联条件。
- `src/DB/Query/MetaQuery.php`：meta_query 参数，生成 meta 表关联条件。
- `src/DB/Query/DateQuery.php`：date_query 参数，生成日期范围条件。
- `src/DB/Query/QueryBindings.php`：表名、主键、外键与字段白名单，由调用方注入条件类。
- `src/DB/Loader/PostDataLoader.php`：结果集的 meta / term 批量预取与按 post_id 读取；meta 部分委托 `MetaDataLoader`，term 联表查询留在本类。
- `src/Api/Query/PostsQueryParamsParser.php`：GET 查询串到查询参数的转换器，见第 8 节。

构造函数从 `$GLOBALS['wpdb']` 取当前域名连接，与 `Row` 一致；多域名下无需传参。

## 2. 用法

```php
$query = new App\DB\Query\PostsQuery();
$posts = $query->query( array(
	'post_type'      => 'post',
	'post_status'    => 'publish',
	'author'         => 2,
	'orderby'        => 'menu_order',
	'order'          => 'ASC',
	'posts_per_page' => 10,
	'paged'          => 1,
) );
```

返回 `ARRAY_A` 行数组，无匹配时为空数组；不返回总数，需要分页总数字段请另做统计。

输出列收窄在 `PostsQuery::selectColumns()`：只 SELECT ID、post_author、post_date、post_date_gmt、post_title、post_content、post_excerpt、post_status、post_name、post_parent、guid、menu_order、post_type、post_mime_type、comment_count、post_modified、post_modified_gmt，与 `GET /api/query/post` 的字段白名单一致。`post_password`、`post_content_filtered`、`to_ping`、`pinged` 不落地到结果行；`AbstractQuery::selectColumns()` 默认仍是 `表.*`，其他表按需覆盖。传 `omit_content => true` 时再去掉 `post_content`，供列表页省掉正文读取开销。

列表查询分两步执行：先用共享子句只 SELECT 主键，得到本页 ID 后，再按主键 `IN` 回表取完整行，并按 ID 查询的顺序还原结果。这样 `GROUP BY` / `ORDER BY` 的临时表不带 `post_content` 等大字段，回表只走主键；`omit_content` 开启后回表也不读正文。`posts_per_page=-1` 时跳过拆分，避免拼出超长 `IN`。

字段参数：`p`、`post_parent`、`author`、`post__in`、`post__not_in` 接受整数或整数数组；
`post_type`、`post_status`、`post_name`、`name` 接受字符串或字符串数组；`s` 对标题和正文做 LIKE 匹配，通配符会被转义。

排序参数：`orderby` 支持 `ID`、`post_date`、`post_modified`、`post_title`、`menu_order`、`comment_count`、`post_author`、`rand`；`order` 只接受 `ASC` / `DESC`。

排序字段的安全边界在请求参数层：`$_GET` 的 `orderby` 由 `PostsQueryParamsParser` 做枚举校验，非法值返回 400、不进入查询层。查询类信任内部调用方：裸字段名补本表前缀，带表名或别名限定的表达式（如 `pa.total_views`）原样拼入 ORDER BY，不再做字段白名单校验；底层只保留排序方向与非空字符串的形态校验。`default-hooks.php` 的 `clauses` 钩子认 `orderby=total_views`，在改写 ORDER BY 片段为统计表限定表达式的同时 JOIN `wnd_analyses`；核心只认参数，不判断内容类型，排序片段由 `OrderQuery` 先行拼好再按同一参数改写。`default` 主题另在 `pre_query` 给未显式指定排序的 radio 列表设语义值 `total_views`，主题业务与核心能力分开。该排序结果不随统计表写入失效，只在列表缓存 TTL 内保持旧值。见 `default-hooks.php` 与 `themes/default/hooks.php`。

分页参数：`posts_per_page` 默认 10，设为 -1 表示不限制行数；`paged` 从 1 起；传 `offset` 时忽略 `paged`。默认按 `post_date DESC` 排序。

字段不在这个清单里时直接抛 `InvalidArgumentException`，不静默忽略，避免拼出错误条件。

## 3. 查询参数与 SQL 钩子

最终参数存为基类的 `$args` 属性，下游各环节直接读取，不再层层传参。默认值合并后，`query()` 先调用 `parseArgs()` 原地规整 `$args`，posts 在此把 `omit_content`、`cache_thumbnails`、`cache_views` 归一成布尔（API 参数经转换器已是布尔，前端模板直传数组时可能是字符串），再过 `wkr_posts_pre_query` 改写。基类默认不处理，新增查询类可覆写。前置钩子看到的是规整后的参数，写入时按最终形态给值（布尔就给 `true` / `false`），不会再二次规整。一次查询只对应一个实例，不要用同一实例嵌套执行两次查询。

四个过滤器按触发顺序：

- `wkr_posts_pre_query`：合并默认参数后、拼 SQL 前过滤查询参数，回调签名为 `function ( array $args ): array`，只需一个参数。返回数组即最终参数，后续钩子、取行和预取都用它；返回非数组抛 `InvalidArgumentException`。作用类似 WP 的 `pre_get_posts`，但改的是参数数组而不是查询对象。
- `wkr_posts_clauses`：过滤 `array( join, where, groupby, orderby, limit )`，每个值都是 SQL 片段字符串；过滤后的子句同时用于取 ID 和回表两条 SQL，因此只触发一次。
- `wkr_posts_request`：过滤最终取行 SELECT 全文，可追加优化提示或改写整条语句；只取 ID 的 SQL 不过该钩子。
- `wkr_posts_results`：最终取行执行后过滤结果行，供调用方按 ID 批量预热自定义统计；仍只触发一次。该钩子由 `AbstractQuery::query()` 在取行结束后统一触发，ID 查询为空时也一样，子类只返回原始行，不再自行调用。

后三个回调的第二个参数是最终查询参数，需要 `acceptedArgs=2`。前置钩子只触发一次，两步查询的空 ID 分支也一样。

`update_post_meta_cache`、`update_post_term_cache` 默认 `true`。结果钩子执行后，`PostsQuery` 按最终参数里的开关对结果行批量预取 meta / term，做法见第 10 节。缩略图附件与浏览量统计也在这里与 meta / term 并列预热：开关 `cache_thumbnails`、`cache_views` 默认均为 `true`；缩略图先从已预热的 meta 读 `wnd_meta._thumbnail_id`，再按附件 ID 预热附件行，浏览量按文章 ID 预热统计行，分别由 `AttachmentLoader` / `AnalysisLoader` 填入行级持久缓存，逐条读取函数直接命中。关闭开关只跳过预取，不会跳过结果钩子；关掉后读取端按单条查询回填，字段仍按第 9 节规则输出。前端模板查询与接口共用这套预热，也共用 `attachRelatedData()` 一次补齐 `thumbnail` / `total_views` 等展示字段，不各写一套。

在 `default-hooks.php` 中追加自定义过滤条件：

```php
add_filter( 'wkr_posts_pre_query', static function ( array $args ): array {
	$args['post_type'] = 'page';

	return $args;
} );

add_filter( 'wkr_posts_clauses', static function ( array $clauses, array $args ): array {
	if ( isset( $args['language'] ) ) {
		$clauses['where'] .= ' AND post_language = ' . $GLOBALS['wpdb']->prepare( '%s', $args['language'] );
	}

	return $clauses;
}, 10, 2 );
```

自定义参数不会进入字段条件，但会原样传给钩子，调用方自行决定含义。走接口的查询串若需传入自定义参数，必须先在 `PostsQueryParamsParser` 的白名单里登记，否则会被转换器忽略。

根目录 `default-hooks.php` 有两个真实生效的查询例子：一是按 `args['s']` 把 `wkr_posts_clauses` 收到的搜索片段替换为只匹配 `post_title` 的条件，让搜索词忽略正文；二是按 `orderby=total_views` JOIN `wnd_analyses` 并改写排序片段。前者按同一套 `esc_like` + `prepare` 重建整段条件再做精确替换，不用正则改已插值的 SQL，避免搜索词含引号或 `OR` 时被误伤；后者配合 `default` 主题的 `wkr_posts_pre_query` 给 radio 列表设排序值。回归用例见 `tests/13-HookSqlTest.php`。

## 4. tax_query

`TaxQuery` 生成 JOIN / WHERE / GROUP BY 片段。`IN` 按 WP_Query 的方式先把 terms 按 taxonomy 解析成 `term_taxonomy_id`，再 `LEFT JOIN term_relationships` 用索引列过滤，最后按 `wp_posts.ID` 分组去重；这样由关联表驱动查询，避免每行 posts 都跑一遍相关子查询。`NOT IN` / `AND` 用子查询排除或计数，`EXISTS` / `NOT EXISTS` 仍用关联子查询判有无。

支持的键：

- `relation`：`AND`（默认）或 `OR`，连接多个条款。
- `taxonomy`：必填，分类法名。
- `field`：`term_id`（默认）、`term_taxonomy_id`、`slug`、`name`。
- `terms`：单个值或值数组；`IN` / `NOT IN` / `AND` 必填。
- `operator`：`IN`（默认）、`NOT IN`、`AND`、`EXISTS`、`NOT EXISTS`。

```php
$posts = $query->query( array(
	'tax_query' => array(
		'relation' => 'AND',
		array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => array( 'news' ) ),
		array( 'taxonomy' => 'post_tag', 'operator' => 'NOT EXISTS' ),
	),
) );
```

`AND` 运算表示同一个 post 必须同时命中每个 term；空 `terms` 的 `IN` / `AND` 返回空结果，`NOT IN` 不产生限制。层级关系（`include_children`）不在精简范围内，需要包含子项时由调用方先展开 `terms`。

## 5. meta_query

`MetaQuery` 用 EXISTS 子查询查 meta 表，不会因多条 meta 产生重复主表行。

- `relation`：`AND`（默认）或 `OR`，连接多个条款。
- `key`：必填，meta_key。
- `value`：比较值；`IN` / `NOT IN` 传数组，其余传标量，`EXISTS` / `NOT EXISTS` 不需要。
- `compare`：默认 `=`，支持 `=`、`!=`、`>`、`>=`、`<`、`<=`、`LIKE`、`NOT LIKE`、`IN`、`NOT IN`、`EXISTS`、`NOT EXISTS`。
- `type`：默认 `CHAR`，`NUMERIC` 按数值转换后比较，支持小数。

```php
$posts = $query->query( array(
	'meta_query' => array(
		'relation' => 'AND',
		array( 'key' => 'color', 'value' => array( 'blue', 'red' ), 'compare' => 'IN' ),
		array( 'key' => 'price', 'value' => 100, 'compare' => '<', 'type' => 'NUMERIC' ),
	),
) );
```

条款不嵌套；`LIKE` 自动转义通配符，空 `IN` 返回空结果，空 `NOT IN` 不产生限制。`NOT IN` 表示没有任何 meta 命中列表，与 WP 的 JOIN 写法（存在某条 meta 不命中）不同；`EXISTS` 即使传了 value 也只判断 meta_key 存在。

## 6. date_query

`DateQuery` 把日期部件转成半开区间，用带表前缀的范围条件比较，对日期列索引友好。

- `relation`：`AND`（默认）或 `OR`，连接多个条款。
- `column`：`post_date`（默认）或 `post_modified`。
- `year` / `month` / `day` / `hour` / `minute` / `second`：整数，使用部件时必须给 `year`，未给的更小单位从最小值起算。
- `after` / `before`：完整 `YYYY-MM-DD HH:MM:SS` 字符串，按字符串顺序比较。
- `inclusive`：默认 `true`，决定 `after` / `before` 是否包含边界。

```php
$posts = $query->query( array(
	'date_query' => array(
		array( 'year' => 2026, 'month' => 12 ),
		array( 'after' => '2026-12-01 00:00:00' ),
	),
) );
```

同一条款内的部件与边界按 `AND` 合并；不支持周、星期、相对日期与嵌套条款。

## 7. 复用到 users / comments

`MetaQuery` / `OrderQuery` / `DateQuery` 不绑定具体对象类型，表、主键、外键与字段白名单由 `QueryBindings` 传入。
`PostsQuery` 已注入 posts 绑定；查 comments 时传另一份即可，条件类不用改：

```php
$bindings = new App\DB\Query\QueryBindings( array(
	'table'        => $wpdb->comments,
	'primaryKey'   => 'comment_ID',
	'metaTable'    => $wpdb->commentmeta,
	'foreignKey'   => 'comment_id',
	'orderColumns' => array( 'comment_date', 'comment_ID', 'comment_author' ),
	'dateColumns'  => array( 'comment_date' ),
) );

$where = ( new App\DB\Query\MetaQuery( $wpdb, $bindings ) )->build( array(
	array( 'key' => 'rating', 'value' => 5, 'type' => 'NUMERIC' ),
) );
```

`orderby` 与 `column` 的默认值为各自白名单的第一项；传 posts 字段给 users / comments 绑定会抛 `InvalidArgumentException`。
`PostsFieldQuery` 与 `TaxQuery` 仍绑定 posts，不在复用范围内。

`UsersQuery` 已继承 `AbstractQuery` 并接入接口，见 `docs/13-Users查询类.md`。新增这类查询只需提供 `makeBindings()`、`hooks()` 与 `where()`：前者返回该表的绑定，后者声明 `wkr_users_*` / `wkr_comments_*` 钩子，最后收集自己的字段条件。分页、排序、SQL 拼装与公共条件不用重写。输出含敏感列时再覆盖 `selectColumns()` 收窄列；需要追加表关联时再覆盖 `objectClauses()` 提供 JOIN / WHERE / GROUP BY。

## 8. GET 参数转换

`src/Api/Query/PostsQueryParamsParser.php` 把 HTTP 查询串转成 `PostsQuery` 参数，参数形态转换与合规校验都在这里完成，接口层不再重复校验；不查库、不判权限。转换规则参考 Wnd 的 `parse_query_vars`：

- 短别名：`type`→`post_type`、`status`→`post_status`、`search`→`s`、`pages` / `page`→`paged`、`number` / `per_page`→`posts_per_page`。
- 前缀：`_post_{field}` 映射 posts 字段，`_meta_{key}` 映射等值或存在性条款（值 `exists` / `not_exists` 转 `EXISTS` / `NOT EXISTS`），`_term_{taxonomy}` 映射分类条款（数字按 `term_id`，否则按 `slug`）。
- 白名单键透传：`p`、`author`、`post__in`（逗号分隔转整数数组）、`orderby`、`order`、`offset`、`omit_content`、`cache_thumbnails`、`cache_views`，以及三组查询参数。
- `meta_query` / `tax_query` / `date_query` 传 JSON 字符串，结构与第 4 / 5 / 6 节的 PHP 数组相同，字段名一致；带 `relation` 时顶层用 JSON 对象、条款放在数字键下：
  `{"relation":"AND","0":{"key":"color","value":"blue"},"1":{"key":"price","value":100,"compare":"<","type":"NUMERIC"}}`。
- 字符串 `true` / `false` 转成布尔值；白名单之外的键忽略，避免客户端任意键进入查询层。
- `order` 走枚举校验，`orderby` 走 `PostsQueryParamsParser::ORDERBY` 枚举校验（不含 `rand` 这类耗时排序，带限定的表达式不接受客户端传入），`page` / `per_page` 必须为正整数且 `per_page` 不超过 100；`post_type` 不设白名单，任意类型直接透传给查询类。
- `status` 只做别名转换，不设默认值、不判权限；状态与作者范围由 `src/Permission/PostQueryPermission.php` 在转换后裁决。

形态或取值错误抛 `InvalidArgumentException`，由接口层统一转成 400（错误码 `invalid_query`）。字段值合规性（`orderby` 白名单）在本转换器完成，查询类只校验排序方向与非空字符串的形态。

查询权限集中在 `PostQueryPermission`：公开查询只读公开状态（默认 `publish`，`wkr_posts_public_statuses` 可放行其他状态），不限作者；面板查询持有 `edit_posts` 时可查自己全部状态、作者限定为当前用户；持有 `manage_others` 时可查任意作者的任意状态。缺省面板状态取 `show_in_admin_all_list` 声明集合。缓存键在收窄后计算，不同权限范围不会互相命中。

## 9. 接口接入

`GET /api/query/posts` 已接入：`validate()` 先调转换器再应用查询权限，`query()` 调 `PostsQuery` 并给结果行挂上关联数据。对外返回 `items` / `has_more` / `page` / `per_page`，其中 `items` 每行在 posts 字段之外附带 `meta` 与 `terms`：

```json
{"ID": 1, "post_title": "Alpha", "link": "/post/1", "thumbnail": "", "total_views": 0, "meta": {"color": ["blue"]}, "terms": {"category": [{"term_id": 10, "name": "News", "slug": "news", "id": 10}, {"term_id": 11, "name": "Featured", "slug": "featured", "id": 11}]}}
```

`meta` 是 `meta_key => 值列表`，接口出口按 `wkr_posts_public_meta` 白名单输出，默认不公开任何键，见第 10 节；`terms` 是 `taxonomy => term 列表`，每项含 `term_id`、`name`、`slug`，并补 `id` 别名（同 `term_id`，供前端列表作 key），始终输出。`link` 按主题声明生成。`thumbnail` 从 `wnd_meta` 的 `_thumbnail_id` 子键解析附件 URL，缺 meta 或附件记录时为空串，前端回退占位图；`total_views` 取 `wnd_analyses.total_views`，统计缺行为 0。传 `omit_content=true` 时结果行不含 `post_content`，默认保留。多取一条判断 `has_more`，显式传 `offset` 避免翻页偏移被放大。列表缓存依赖 posts / postmeta / term 相关表及 `wnd_attachments`；`wnd_analyses` 刻意不列入，浏览量短暂滞后可接受，缓存条目里的 `total_views` 随快照保存。

真机示例：

```text
GET /api/query/posts?status=publish&search=Alpha&number=10
GET /api/query/posts?number=20&omit_content=true
GET /api/query/posts?_meta_color=blue&_term_category=news
GET /api/query/posts?meta_query=[{"key":"color","value":"blue"}]
GET /api/query/posts?tax_query=[{"taxonomy":"category","field":"slug","terms":["news"]}]
GET /api/query/posts?date_query=[{"after":"2026-01-01 00:00:00"}]
```

JSON 参数需 URL 编码；调试时看响应 `meta.sql` 可确认实际 SQL 与批量预取效果。

## 10. meta / term 批量预取

批量查出 posts 后逐条读 meta / term 会形成 N+1。`PostsQuery` 在结果钩子返回后调用 `PostDataLoader::prime()`：一条 `IN` 查询取回整批 meta，一条三表联表查询取回整批 term（含 `name` / `slug`），按 `post_id` 分组写进 `ObjectCache`：meta 走持久缓存，term 走带三表代际的持久缓存，后端未启用或 `cache.ttl` 非正时两者均退回请求内缓存。100 个 ID 为一块，分批查询。

请求内层由 `Application::handle()` 每请求清空；meta 的持久层写库后由 `Rows` 按对象 ID 失效组键。键名与 WP 的 `post_meta` / `{taxonomy}_relationships` 不同，避免与旧读取端互相干扰。

`PostDataLoader` 对外只有两个方法：`prime()` 按开关批量预取，`attach()` 给结果行挂上 `meta` / `terms`。meta 与 term 的读取、未命中回填都在 loader 内部完成，本类不另暴露单条读取入口。单条读取由共用的 `MetaDataLoader::meta()` 提供：`get_post_meta()` 与 `UserDataLoader` 侧的 `get_user_meta()` 都走它，缓存组名分别取 `PostMeta::CACHE_GROUP` / `UserMeta::CACHE_GROUP`，与这里的预热共用同一份按对象 ID 组织的缓存，所以列表预热过的 ID 在模板里调全局函数也能直接命中。

接口与前端模板统一调用 `PostsQuery::attachRelatedData()`，它经 `PostDataLoader::attach()` 在同一遍循环里挂上 `meta` / `terms` 并调用 `wkr_decorate_post_row()` 补 `thumbnail` / `total_views`；`query()` 仍返回原始 posts 行，查询类语义不变。

底层 loader 与前端模板都拿到全量 meta，不做对外收窄。只有 `<abbr title="GET /api/query/posts">公开列表接口</abbr>` 在 `Posts::query()` 里按 `wkr_posts_public_meta` filter 收窄结果行的 `meta`：默认一个都不公开，要放行某些键就在 `default-hooks.php` 注册该 filter 返回 meta_key 数组，如 `array( 'color' )`。收窄放在 `attachRelatedData()` 之后——缩略图要从全量 `wnd_meta` 读 `_thumbnail_id`，先过滤会丢缩略图。内部读取（含缩略图预热）与前端模板不受该 filter 限制。`terms` 不属于 meta，始终输出。详见 `docs/14-Hooks清单.md` 第 3 节。

不读取 meta / term 的接口可把 `update_post_meta_cache` / `update_post_term_cache` 传 `false`，省掉这两条预取 SQL；不展示缩略图 / 浏览量的接口可把 `cache_thumbnails` / `cache_views` 传 `false`，省掉附件行与统计行的预取。关掉开关后读取端会按单条查询回填，`meta` / `terms` / `thumbnail` / `total_views` 仍按上面的规则输出，只是失去批量预取的收益。

## 11. 异常与日志

参数错误抛 `InvalidArgumentException`，前置条件不满足抛 `LogicException`。查询类不抛 `HttpException`；未捕获时由 `Application` 记入 `exception.log` 并返回 500，接口层需要 400 时自行捕获并转换。

## 12. 代码位置与测试

实现位于 `src/DB/Query/`，钩子标签在 `PostsQuery::hooks()` 声明，四个钩子都在 `AbstractQuery::query()` 触发。
回归测试 `tests/09-PostsQueryTest.php` 用 SQLite 内存库验证字段条件、排序分页、四组钩子，tax_query / meta_query / date_query 各运算符，批量预取的 SQL 条数与开关，以及用 users / comments 绑定复用条件类；`tests/10-PostsQueryParamsParserTest.php` 覆盖转换器规则与 posts 接口端到端查询。运行方式见 `docs/00-文档导航.md`。
