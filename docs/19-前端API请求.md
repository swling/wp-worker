# 前端 API 请求

## 范围

`assets/wkr.js` 是前后台共用的公共脚本，当前承载 API 请求层，暴露全局 `WKR_API`，不依赖任何框架。它把登录、请求携带凭证和信封解析收在一处，任何页面引入后即可使用。后台面板在 Vue 之前引入它，`WKR_ADMIN.request()` 只是它的薄封装。

令牌由服务端写入 httpOnly cookie（`SameSite=Strict`），浏览器自动携带，脚本读不到也不持久化，详见 `docs/08-认证与令牌.md`。

## 引入与配置

页面在业务脚本之前加载：

```html
<script src="/assets/wkr.js"></script>
```

默认接口前缀是 `/api`。api_only 站点在任何请求之前调用 `WKR_API.configure({ base: '' })`，接口路径就不再带 `/api`。

## 接口

- `WKR_API.login( username, password )`：POST 登录接口，成功时服务端写 httpOnly cookie。
- `WKR_API.logout()`：POST 登出接口，服务端发过期 cookie 清除登录态。
- `WKR_API.request( path, params, options )`：统一请求，返回信封里的 `data`；失败时抛 `Error`，带 `status` 与 `code` 字段。

`path` 以 `/` 或 `http` 开头时按完整地址请求，其余拼到 `base` 之后。`params` 是查询串对象，空值自动丢弃。

`options` 支持三个键：

- `method`：默认 `GET`。
- `body`：存在时用 JSON 提交并自动加 `Content-Type`。
- `acceptFailure`：健康检查用 503 表达故障但仍返回完整响应体，设 `true` 时按状态字段自行判定，不因非 200 抛错。

失败请求抛出的 `Error` 带 `status`、`code`、`errors`。`errors` 来自 422 的 `error.errors`，为字段名到消息的映射，表单据此把消息显示到具体输入下方；无字段错误时为空对象。

## 凭证流程

每个请求都带 `credentials: include`，由浏览器自动附上同源 cookie；脚本不读写令牌。续签由服务端在响应里直接写新 cookie，前端无需处理响应头。写操作会在服务端校验同源 `Origin` / `Referer`，跨站 POST 返回 403。遇到 401 抛错并带 `unauthorized` 错误码，调用方据此跳登录。公开接口没有 cookie 也照常请求，不受影响。

由于脚本读不到 httpOnly cookie，页面若需知道登录态，由服务端渲染时判断 cookie 是否存在并注入标记；这个标记只用于界面显示，权限仍由服务端与 API 判定。

令牌格式、有效期与续签阈值见 `docs/08-认证与令牌.md`。

## posts 默认排序

posts 查询在无显式 `orderby` 时一律按 `post_date DESC`：查询类绑定白名单首项是 `post_date`，后台文章列表默认排序、`rootPost()` 取同 slug 最新一篇也都用 `post_date`。显式传入的排序（如按标题、菜单顺序）不受影响。
