# Hooks 清单

本文列出项目里所有现成的 action 与 filter，供两件事使用：改动前先查有没有现成的钩子可直接挂载，不必改核心代码；开发功能时按第 7 节的方法预想该在哪些点留扩展位。

钩子的机制、注册约束、函数签名见 `docs/10-Hook钩子.md`，本文只列清单与用途。项目级定制写在根目录 `default-hooks.php`，站点级定制写在 `themes/{主题}/hooks.php`，请求开始后不能再注册。

## 1. 数据访问层（Row）

`src/DB/Row.php` 的读写方法在固定节点挂钩子，标签里的 `{object}` 由子类的 `$object` 决定。当前取值：

analysis、attachment、auth、comment、comment_meta、link、mail、option、post、post_meta、term、term_meta、term_relationship、term_taxonomy、transaction、user、user_meta、wnd_term、wnd_user。

读取：

- `wkr_{object}_get_data`（filter）：`find()` / `get()` / `getBy()` 查库前触发，值为 `null`。回调返回非 null 即短路查询、直接作为结果返回；`acceptedArgs=2` 可再收 `$where` 条件数组。
- `wkr_{object}_insert_data`（filter）：`insert()` 写库前过滤待插入的关联数组，返回空数组则取消写入。
- `wkr_{object}_update_data`（filter）：`update()` 写库前过滤 `$data`，`acceptedArgs=2` 可再收 `$where`；返回空数组则取消更新。

写入与删除的 action：

- `wkr_before_{object}_insert`：`insert()` 必填校验后、写库前，参数 `$data`。
- `wkr_after_{object}_inserted`：`insert()` 写库成功后，参数 `$id`、`$data`（`acceptedArgs=2`）。
- `wkr_before_{object}_update`：`update()` 与 `incMultiple()` 写库前，参数 `$data`、`$where`、`$oldRow`（`acceptedArgs=3`）。
- `wkr_after_{object}_updated`：两者写库后受影响行数大于 0 时触发，参数 `$where`、`$data`、`$affected`、`$oldRow`、`$newRow`（`acceptedArgs=5`）。批量更新只触发一次。
- `wkr_{object}_status_changed`：子类声明 `$statusColumn` 后，`insert()` 与 `update()` 写库成功且状态列新旧值不同时触发，排在 `after_*` 之前；参数 `$id`、`$oldStatus`、`$newStatus`、`$oldRow`、`$newRow`（`acceptedArgs=5`）。insert 的旧态与 `$oldRow` 为 `null`；Posts 声明 `post_status`，其余表按需声明。
- `wkr_before_{object}_delete`：`delete()` 写库前，参数 `$where`、`$oldRow`（`acceptedArgs=2`）。
- `wkr_after_{object}_deleted`：`delete()` 写库后受影响行数大于 0 时触发，参数 `$where`、`$affected`、`$oldRow`（`acceptedArgs=3`）。

`$oldRow` 与缓存失效共用写前读出的整行快照，不额外查库；`$where` 命中主键或 `$uniqueKeys` 时有值，非身份条件的批量写为 `null`。`$newRow` 为 `$oldRow` 合并写入值后的整行，只用于 update 的 after 与状态迁移。`incMultiple()` 走的是 update 那对 action，`$data` 是列名到增量的映射，不是最终 SQL，其 `$newRow` 为 `null`。

## 2. 查询层（AbstractQuery）

`src/DB/Query/AbstractQuery.php` 的 `query()` 在四个点挂 filter，两个子类各有自己的标签。

posts 四个：`wkr_posts_pre_query`、`wkr_posts_clauses`、`wkr_posts_request`、`wkr_posts_results`。
users 四个：`wkr_users_pre_query`、`wkr_users_clauses`、`wkr_users_request`、`wkr_users_results`。

- `{object}_pre_query`：合并默认参数后、拼 SQL 前过滤查询参数，回调只收 `array $args`，返回数组作为最终参数（类似 WP 的 `pre_get_posts`，但改的是参数数组）；返回非数组抛 `InvalidArgumentException`。后续三个钩子、取行、结果预取都拿到最终参数。
- `{object}_clauses`：过滤 `array( join, where, groupby, orderby, limit )`，拼 SQL 前改条件。
- `{object}_request`：过滤拼好的完整 SELECT 语句，执行前改 SQL。
- `{object}_results`：过滤查出的结果行；结果钩子返回后才由查询类预取 meta / term，所以这里拿到的是最终行。

后三个回调的第二个参数是最终查询参数 `array $args`，需 `acceptedArgs=2`。posts 列表内部先取 ID 再按主键回表：`pre_query` 与 `clauses` 只触发一次，`request` 与 `results` 只作用于最终取行查询，也各触发一次。users 仍是一条 SQL。

`default-hooks.php` 当前挂载两个实际用例：`wkr_posts_clauses` 认 `orderby=total_views`，JOIN `wnd_analyses` 并改写排序片段；另一个把搜索条件从标题加正文改成只匹配标题，按参数重建条件片段做精确替换，不对插值后的 SQL 用正则。`themes/default/hooks.php` 再经 `wkr_posts_pre_query` 给未指定排序的 radio 列表设 `total_views`，两者合起来生效。

## 3. 接口输出层（白名单）

meta 可能含私密数据，默认一个都不公开。两个 filter 决定接口对外输出哪些 meta_key：

- `wkr_posts_public_meta`（filter）：在 `src/Api/Query/Posts.php` 的 `Posts::filterPublicMeta()` 里触发，值为 `array()`。回调返回允许公开的 meta_key 数组，如 `array( 'color', 'price' )`。
- `wkr_users_public_meta`（filter）：在 `src/Api/Query/Users.php` 的 `Users::filterPublicMeta()` 里触发，用法同上，如 `array( 'locale' )`。

回调只取非空字符串作为键，其余忽略；返回空数组即接口不输出任何 meta。过滤只发生在 API 出口：底层 loader 返回全量 meta，前端模板自行取舍，两者都不受这两个 filter 限制。每次接口查询触发一次回调，不逐行触发——收窄在 `attach` 之后进行，避免过滤掉缩略图所需的 `wnd_meta`。terms 不属于 meta，不受白名单影响。

文章状态集中在 `src/Schema/PostStatuses.php` 声明：内置 publish / future / private / pending / draft / auto-draft / trash / inherit，每个带 label、public、private、protected、internal、show_in_admin_all_list、show_in_admin_status_list、show_in_editor、writable、publication 属性。查询权限由 `src/Permission/PostQueryPermission.php` 收口，status 动作白名单、PPC 发布态判定与列表/编辑器下拉都从这里读取。

- `wkr_post_statuses`（filter）：`PostStatuses::getAll()` 触发，值为内置状态数组（状态名到属性）。回调可改属性、新增状态、删除状态，返回数组须为「状态名 => 属性」；属性只取已知键，缺省补 false、label 补空串。主题在 `themes/{主题}/hooks.php` 注册即可，核心代码不改。label 写英文原文、不翻译，另可给 `text_domain` 指定词表域（缺省 `wkr`，主题可填自己的主题名）；展示层从声明读原文与域后调 `__( 原文, 域 )`，译文放对应域的词表，核心模块也能翻译主题新增的状态。状态表与内容类型声明一样是进程级缓存，钩子只在首次构建时触发，不随语言变化、每请求不清理。运行时增删钩子后须自行调 `PostStatuses::reset()`，否则读到缓存快照。新增 public 状态即进公开查询白名单，同时自动归入 publication（写入需要 publish_posts，作者不能绕过审核）；新增 writable 状态即允许 status 动作写入，新增 show_in_editor 状态即进编辑器下拉。
- `wkr_posts_public_statuses`（filter）：`PostQueryPermission::applyQueryScope()` 裁决公开请求的状态范围时触发，值为 `PostStatuses::getPublicNames()`（默认 `array( 'publish' )`）。这是公开查询的便捷覆盖入口，非数组回落声明默认值；主题也可直接改状态的 public 属性，效果相同。只影响公开请求，`context=admin` 的面板查询不走这里；面板查询持有 `edit_posts` 可查全部状态，未持有 `manage_others` 时作者强制限定当前用户。

## 4. post 写动作（Api\Action\Post）

文章发布、编辑、状态与删除的权限集中在 `src/Permission/PostPermissionController.php`（PPC），写动作与编辑装载只调用它，不再各自判断。PPC 挂三个既有 filter，规则由部署裁决，核心不写死：

- `wkr_allowed_post_types`（filter）：`checkCreate()` / `guardTypeAllowed()` 调用，值为 `PostTypes::getWritableNames()`，即主题声明中 `writable` 为 true 的类型。回调只能从该列表里收窄；未声明、`writable=false` 或被回调移除的类型按 400 拒绝。
- `wkr_insert_post_status`（filter）：`resolveStatus()` 调用，第一参数为 PPC 按常规发布模型算出的默认 `post_status`（匿名 pending；持有 `publish_posts` 的用户按请求状态、未指定则 publish；普通用户公开发布态 publish / future 降级 pending，private 与草稿等非公开状态尊重请求），`acceptedArgs=3` 再收 post 分区 `$postFields` 与文章 ID `$postId`（新建为 0）。回调返回最终写库的 `post_status`；这是常规情况之外的部署定制点，不挂回调即用默认策略。终态仍要过 PPC 的发布能力守卫与 `PostStatuses::isWritable()` 校验：无 `publish_posts` 时写 `publish` 或 `future` 一律 403，过滤器不能用来放行定时发布（`future` 到点自动公开，等价于立即发布），改写为非可写状态则抛 422。
- `wkr_can_insert_post`（filter）：`guardCanInsert()` 调用，值为 `array( 'status' => 1, 'msg' => '' )`，`acceptedArgs=3` 再收 post 分区与文章 ID。回调返回 `status=0` 拒绝写入（403），`msg` 为拒绝原因（调用方原文，需自带多语言）；非 0 放行。
- `wkr_ppc_instance`（filter）：`PostPermissionController::getInstance()` 调用，值为按内容类型解析出的 PPC 实例，`acceptedArgs=2` 再收内容类型。回调可替换实例，但必须仍是 `App\Permission\PostPermissionController` 子类，否则按 400 拒绝。主题也可直接定义 `App\Theme\Permission\PPC_{Type}` 子类覆盖该类型的权限，无需挂 filter。写动作在请求内按内容类型缓存实例，同类型只解析一次；匿名门禁走静态入口，不触发本 filter。
- `wkr_get_post_edit`（filter）：`src/Api/Query/Post/Edit.php` 组装编辑上下文后触发，值为 `array( post, terms, term_options, meta )`，`acceptedArgs=2` 再收文章 ID（自动草稿路径为新建/接管的草稿 ID）。回调可追加部署字段（如缩略图、附件 URL）；返回数组作为最终响应。

## 5. 横切项

- `wkr_rate_limit_params`（filter）：`src/Http/RateLimiter.php` 调用，值为 `array( max, window )`，`acceptedArgs=2` 再收接口完整类名 `$apiClass`。可按时类名分派放宽或关闭限流，`max<=0` 不限流，`window<1` 按 1 秒。详见 `docs/09-运维横切项.md`。
- `wkr_redis_connection_params`（filter）：`src/Cache/Backend/RedisConnection.php` 每请求配置连接时调用，值为 `array( host, port, password, database )`，`acceptedArgs=2` 再收当前 `Config`。返回数组作为最终连接参数并参与连接标识；返回非数组按类内默认值处理。默认连接参数不进 `config.php`，详见 `docs/07-Redis缓存与失效通知.md`。
- `wkr_response_ready`（action）：`src/Application.php` 响应已组装、尚未发送时触发，参数 `Request`、`Response`（`acceptedArgs=2`）。适合上报、通知等附加处理；要改响应请直接改接口类。预检请求短路时不触发。详见 `docs/10-Hook钩子.md` 第 5 节。

附件存储只有一条自有扩展点；物理文件删除复用 Row 自带的 `wkr_before_attachment_delete`：

- `wkr_attachment_url`（filter）：`AttachmentService::getAttachmentUrl()` / `buildAttachmentUrl()` 拼出默认相对路径 URL 后触发，第一参数为 URL，`acceptedArgs=2` 再收附件记录数组，返回最终可访问 URL。`OssService` 在 `default-hooks.php` 顶部由 `registerHooks()` 注册 `rewriteUrl()`，按附件记录判断公开/私有后拼 URL 或签链接，厂商签名实例由 `OssGetway` 产出；签名不设钩子。
- `wkr_before_attachment_delete`（action，Row 自带）：`WndAttachments::delete()` 删记录前触发，参数为删除条件数组（含 `ID`），`acceptedArgs=2` 可再收写前旧行 `$oldRow`，供存储驱动删物理文件。`OssService` 注册 `deleteFile()`，按 ID 查回完整附件行后由 `OssService` 删除远端对象，厂商实例由 `OssGetway` 产出；没有挂载驱动时记录仍会被清掉。

云签名客户端沿用插件的密钥覆盖钩子，便于给特定产品单独指定密钥：

- `wkr_cloud_client_access_info`（filter）：`CloudClientFactory::getApiKey()` 触发，值为 `array()`，`acceptedArgs=4` 再收服务商、产品（DM / sms / oss / captcha）与端点。返回 `['secret_id' => 'xxx', 'secret_key' => 'xxx']` 即覆盖 option `wnd` 中的默认密钥；用于给特定服务商的特定产品、端点配置独立密钥。

查询缓存另有 `Invalidator` 的对外失效方法，不是钩子，见 `docs/07-Redis缓存与失效通知.md`。

翻译前后台共用一套，三个 filter 都在 `src/Function/i18n.php`：

- `wkr_locales`（filter）：值为 `array( 'zh_CN', 'en_US' )`，回调返回可用语言标识数组。
- `wkr_locale`（filter）：值为按 GET `lang`、cookie、浏览器头、默认值依次解析出的语言标识，最后覆盖。只在请求内首次解析时触发（`wkr_locale()` 缓存结果）；worker 每请求由 `Application::handle()` 调 `wkr_locale_reset()` 清空，测试切语言也需显式重置。
- `wkr_plural_index`（filter）：值为复数形式下标，`acceptedArgs=4` 再收 `$number`、`$count`、`$locale`；可扩展其它语言的复数规则。

原文统一写英文，译文在 PHP 渲染阶段写入 HTML；详见 `docs/16-前端路由.md` 与 `docs/17-管理面板.md`。

## 6. 前端页面层

模板变量先放固定的 `request` / `theme` / `isAdmin` / `route`，再由路由追加 taxonomy、slug、post_type、id 等参数。页面与模板查找规则见 `docs/16-前端路由.md`。

前端主题、管理面板与设置页的 `<head>` 都调用 `wkr_head( $view )`，它对齐 `wp_head()`：本身零输出，只触发 action，输出内容全由挂载的回调决定。

- `wkr_head`（action）：`src/Function/frontend.php` 的 `wkr_head( array $view = array() )` 触发，参数为当前模板变量 `$view`。默认回调 `wkr_head_global_data()` 下发 `const wkr = {...}`（版本号 `WKR_VER`、根网址与接口/面板绝对基址、语言、配色与 CDN 规则），`wkr_head_common_styles()` 输出带文件版本戳的公共样式，`wkr_head_page_assets()` 按 `$view['route']['type']` 只挂载当前页面的样式与 defer 脚本，均在 `default-hooks.php` 里 `add_action` 挂载；主题可 `remove_action` 掉默认回调再挂自己的，按页面决定输出什么。详见 `docs/16-前端路由.md`。

模块按类自动加载、路径直接解析，没有模块注册钩子；主题模块走 extra 路径、自带平行目录模板，可覆盖核心同名模板。详见 `docs/20-模块系统.md`。面板只有一个 filter：

- `wkr_admin_menu`（filter）：`DashboardMenu::menu()` 生成核心菜单项后交由回调增删改，再按 `order` 排序、按 role 过滤。主题在 hooks.php 里用它追加 `Demo::getMenuItem()`，不必改面板文件。

## 7. 开发功能时如何预想扩展点

新增一个类或一条流程时，按下面的顺序判断要不要留钩子，只留真实会被用到的点，不为假想需求预埋：

1. 这段数据出门前，外部是否有理由改写或替换？有就留 filter，值作为第一个参数传进去。典型是写库前的 `$data`、返回前的结果行、发出前的响应。
2. 这段数据是否默认不该公开、由部署方决定放行哪些？留一个白名单 filter，默认空不放行。典型是含隐私的 meta 字段。
3. 这个动作发生前后，外部是否需要在此时执行附加处理（通知、上报等）？有就留 action，把上下文作为参数传进去。典型是写入成功后通知、响应就绪后上报。
4. 判断谁来决定：能用一个值表达就用 filter 让它返回新值；只是"发生了一件事"就用 action，不要为了拿返回值滥用 action。
5. 需要多个参数时，在注册处显式声明 `acceptedArgs`，别让回调靠猜；参数顺序一旦发布就不要改。
6. 对照本文前几节，同类的点直接复用现有标签，不要为新接口另起一套命名。数据访问层用 `{object}` 规则，查询层沿用 `{object}_pre_query / clauses / request / results` 四段式。

## 8. 代码位置

- 清单对应的触发点：`src/DB/Row.php`、`src/DB/Query/AbstractQuery.php`、`src/Http/RateLimiter.php`、`src/Cache/Backend/RedisConnection.php`、`src/Application.php`、`src/Permission/PostPermissionController.php`、`src/Permission/PostQueryPermission.php`、`src/Schema/PostStatuses.php`、`src/Api/Query/Post/Edit.php`、`src/Service/AttachmentService.php`、`src/Service/OssService.php`、`src/Getway/OssGetway.php`、`src/Getway/CloudClientFactory.php`、`src/Function/frontend.php` 的 `wkr_head()`
- 翻译 filter 触发点：`src/Function/i18n.php`；面板菜单 filter 触发点：`src/Frontend/DashboardMenu.php` 的 `menu()`
- meta 白名单触发点：`src/Api/Query/Posts.php` 的 `Posts::filterPublicMeta()` 与 `src/Api/Query/Users.php` 的 `Users::filterPublicMeta()`（API 出口，底层 loader 不收窄）；状态白名单触发点：`src/Permission/PostQueryPermission.php` 的 `applyQueryScope()`。
- 查询层标签声明：`src/DB/Query/PostsQuery.php`、`src/DB/Query/UsersQuery.php` 的 `hooks()`；触发点在 `AbstractQuery::query()`
- 数据访问层 `{object}` 取值：`src/DB/Table/` 各子类的 `$object`
- 机制与约束：`docs/10-Hook钩子.md`
- 项目级挂载点：`default-hooks.php`；主题级挂载点：`themes/{主题}/hooks.php`（按 `WKR_THEME` 启动期加载）
