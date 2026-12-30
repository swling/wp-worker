# RowObjectCache 缓存设置、读取、预热与失效流程图

![RowObjectCache 缓存设置、读取、预热与失效流程图](RowObjectCache流程图.svg)

`src/Cache/RowObjectCache.php` 是 `Row` 的缓存读写入口，同时管理两组彼此独立的缓存：

- `row:表名`：按主键或 `$uniqueKeys` 声明的唯一键缓存整行，写库后按对应键精确删除；
- `select:表名`：缓存多行查询结果，键中包含表代际值，写库后递增代际使旧键自然不再命中。

两组都经 `ObjectCache` 读写：先查请求内缓存，未命中再访问持久化后端；未启用持久化或后端异常时退化为只走请求内缓存。所有正文写入都带 `cache.ttl`（默认 300 秒，±10% 抖动），代际键是常驻计数器、不设 TTL。

## 1. 构造与缓存键

`Row::__construct()` 传入 `row_cache`、`select_cache`、`primary_key`、`unique_keys` 四个开关与声明。构造函数把主键与 `$uniqueKeys` 合并为 `identityFields`：主键单独成一组；`$uniqueKeys` 中每个字符串单字段各成一组，每个字段数组作为一组联合身份（字段名排序），例如 `array('term_id', 'taxonomy')` 排序后为 `['taxonomy', 'term_id']`。`normalizeKey()` 先把只含一个值的索引数组降为标量，`matchesIdentity($where)` 再要求条件字段集合**恰好等于**其中一组、且全为标量等值比较、值可正常 UTF-8 编码，才按该身份读写整行；这样 `IN (单值)` 与等值查询共用同一个行级键，写后从行值算出的失效键也与之一致。例如声明 `$uniqueKeys = array('post_id')` 时，按主键与按 `post_id` 查询分别对应同一行的两个缓存键。

- 行级键：`md5(规范化 where)`，规范化会按键排序、索引数组再按值排序，并给标量附加类型标记，避免类型碰撞与顺序不同产生不同键；关联数组只排键不排值，保留字段与条件的对应关系；
- 多行键：`md5(表代际 + 规范化 where)`，查询条件含 `Medoo::raw` 等对象或读不到表代际时返回 null，跳过缓存；
- `$columns` 输出列白名单始终不参与查询与缓存键，查询和缓存都取全列，只在返回前裁剪输出。

## 2. 读取路径

| 入口 | 命中条件 | 未命中处理 |
|---|---|---|
| `getRow($where)` | 开启 `row_cache`、条件匹配 `identityFields` 中某一组（含 `$uniqueKeys` 声明）、`ObjectCache::get()` 命中 | 返回 null，由 `Row::find()` 查库；不缓存空结果 |
| `getSelectRows($where, &$found)` | 开启 `select_cache`、条件可序列化、代际可读且 `ObjectCache::get()` 命中 | `$found` 为 false，由 `Row::select()` 查库 |
| `getRowsByIdentity($field, $ids)` | 开启 `row_cache`、该字段在 `identityFields` 中单独成组 | 只返回已命中的行，供 `primeRowsByIds()` 计算未命中 ID |

`Row::get()` / `getBy()` 统一走 `find()`，`queryByFieldIds()` 统一走 `select()`，因此两类读路径各只有一个入口。

## 3. 设置路径

- `setRow($where, $row)`：只为匹配 `identityFields` 中某一组（含 `$uniqueKeys`）的查询写 `row:表名`，空行不写；TTL 取 `CacheBackendFactory::defaultTtl()`，经 `ObjectCache::getTtlWithJitter()` 加抖动。
- `setSelectRows($where, $rows)`：写 `select:表名`，空结果不写；与行级键分组存放，不回填行级缓存。

## 4. 预热入口

调用方传入身份字段与 ID 列表，经 `Row::primeRowsByIds( $field, $ids )` 预先填满行级缓存，让后续 `find()` 按主键直接命中：

1. 检查 `$persistentRowCache` 开关，对传入 ID 去重并过滤空值；
2. `getRowsByIdentity( $field, $ids )` 批量读已缓存行，算出未命中 ID；仅处理该字段在 `identityFields` 中单独成组的值，全部命中则直接返回；
3. 对未命中 ID 按 `PRIME_CHUNK_SIZE`（100 条）分块执行 `db->select( $table, '*', array( $field => $chunk ) )`，查询失败跳过该块；
4. `setRowsByIdentity( $rows )` 按每一行在 `identityFields` 各组（主键 + `$uniqueKeys`）生成键，用 `ObjectCache::setMultiple()` 一次写入请求内缓存与持久化后端；只写 `row:表名` 组，不写 `select:表名` 的多行结果缓存，避免按不同预取批次写入无人命中的查询缓存。

预热写入同样带 `cache.ttl` ±10% 抖动，写库后的失效规则与普通行级缓存一致。

## 5. 失效路径

`Row::update()` / `delete()` / `incMultiple()` 写库前先调 `loadOldRow()` 取旧行（优先复用行级缓存，未命中才查库），写库且受影响行数大于 0 后按顺序执行两步：

1. `Invalidator::incrementTableGeneration($table)`：清掉 `select:` 组的请求内缓存，再递增表代际。新读算出的多行键随之改变，旧正文等 TTL 回收；递增失败只记日志，并让本请求跳过该表的多行结果缓存。
2. `cleanAfterWrite($oldRow, $writeData, $affected)`：能定位旧行时，`deleteIdentityKeys()` 按旧行与合并写入后的新行算出 `identityFields` 各组（主键 + `$uniqueKeys`）对应的键，用 `ObjectCache::deleteMultiple()` 逐条删除；主键或 `$uniqueKeys` 列被改写时新旧键都清掉，避免唯一值转移后留下脏缓存。无法定位旧行的批量写，退化为 `ObjectCache::flushGroup('row:表名')` 整组清空。

`Row::insert()` 只递增代际：行级层不缓存空结果，插入新行不会让已有缓存失效。绕过 `Row` 直接改库时，用 `Invalidator::invalidate($table)` 递增代际并清空 `row:表名` 组。

## 6. 与总览图的关系

总览见 `docs/24-缓存机制流程图.md`（`docs/缓存机制流程图.svg`），本图展开其中 `RowObjectCache` 的设置、读取、预热与失效细节。完整规则见 `docs/07-Redis缓存与失效通知.md` 第 7 节与 `docs/11-数据库操作类.md`。源文件：`docs/RowObjectCache流程图.svg`。
