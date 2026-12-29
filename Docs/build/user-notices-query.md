# 10WH 站内提醒查询重写

`/user.php?page=notices` 在 `user-notices-data.php` 里用三个 `UNION ALL` 分支拼出提醒流。旧写法在 10 万主题、50 万回复、20 万条审核日志的库上有两处扫描放大：

- 审核分支对每个主题/回复都跑一次 `m.id = (SELECT MAX(id) ...)`；`moderation_logs` 没有内容索引时，每条内容都要全表扫描审核日志。
- 新回复分支先扫全部 50 万条回复、连主题，再对约 35 万条回复逐条执行 `EXISTS (SELECT 1 FROM replies mine ...)`；其实只要先找出用户自己的主题和参与过的主题，再查这些主题的新回复即可。

改写没有改 `userHistoryPage()`、分页或模板：

- 审核分支改为先按用户自己的主题/回复 ID 过滤 `moderation_logs`，按 `content_id` 取 `MAX(id)`，再回表连接最新一条日志。内层 `DISTINCT` 派生表会物化一次用户 ID 集合，避免 MySQL 把半连接变成逐行回查。
- 新回复分支先由“用户自己的公开主题”和“用户公开回复过的主题”汇总候选 `thread_id`（`MAX(is_own)` 去重并标记自有主题），只连接这些主题及其回复；自有主题保留原语义（全部他人公开回复），参与主题保留原时间线条件 `(mine.created_at, mine.id) < (r.created_at, r.id)`。
- 三支 `UNION ALL` 的列、`event_id`、`kind`、排序键 `created_at DESC, event_id DESC, kind` 与总数口径完全不变。没有 DDL、缓存、写入路径或接口变更。

## 本机结果

macOS、PHP 8.5.11、MySQL 8.4.11（私有套接字）。测试库 `probe_forum`：20,000 用户、100,000 主题、500,000 回复、200,000 条审核日志。基线为当前 main `4281123`，候选仅改 `zhongkao/includes/user-notices-data.php`（外加测试）。

同一时刻交替请求两侧 `user.php?page=notices`，各 3 轮：

| 用户与页码 | 改动前 | 改动后 | 倍数 | HTML |
|---|---:|---:|---:|---|
| 用户 3（纯新回复用户），第 1 页（3 轮中位） | 6,066.7 ms | 121.5 ms | **49.9×** | 逐字节一致（13,514 B） |
| 用户 3，第 2 页 | 5,953.2 ms | 120.0 ms | 49.6× | 逐字节一致（13,633 B） |
| 用户 3，第 5 页 | 5,834.4 ms | 121.8 ms | 47.9× | 逐字节一致（11,367 B） |
| 用户 8（同时含审核结果），第 1 页 | 6,348.3 ms | 125.5 ms | 50.6× | 逐字节一致（13,524 B） |
| 用户 8，第 5 页 | 6,380.1 ms | 120.9 ms | 52.8× | 逐字节一致（11,662 B） |

同进程直接执行计数与分页查询，用户 3 从 2,948.8 ms + 2,854.7 ms 降到 66.7 ms + 66.4 ms；拆开看旧的新回复分支计数约 2,540 ms，改写后的两条计数与分页 SQL 均为个位到两位数毫秒。用户 1,000（无主题、无回复）从原写法仍扫全表约 5.8 s 降到 0.7 ms 量级。

## 风险

**低**：纯查询重写，不建索引、不写缓存、不改事务或输出结构；全部结果与旧查询在 5 个测试用户、每用户 6 个页码（含 0、负数、越界）上逐项相同。SQL 只使用 MySQL 5.7 已支持的派生表、`DISTINCT`、`UNION ALL`、`GROUP BY` 与行值比较，无 CTE/窗口函数/优化器提示；本机未跑 MySQL 5.7，Docker 集成仍待环境验证。

## 验证

- 新增 `docker/check-user-notices.php`：在 SQLite 内存库构造自有/参与主题、时间相同按 ID 决胜、仅非公开回复、已删除主题/回复、隐藏回复审核结果、最新审核日志不一致、审核日志多条只取最新、分页截断等场景，对照旧 SQL 断言完整结果数组一致，并检查三类事件都被覆盖。
- 已跑：`php docker/check-user-notices.php`、`php docker/lint.php`、`php docker/check-architecture.php`、`php docker/check-forum-front.php` 与 `php -l`。
