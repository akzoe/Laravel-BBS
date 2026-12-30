# 检查

项目分级检查入口是 `docker/verify`。先按[开发环境](../../README.md)准备依赖，再看帮助。Taskless 和变异检查由 CI 单独调用。

```sh
sh docker/verify --help
```

## 选级别

| 情形 | 命令 |
|---|---|
| 只查语法，无需安装 Laravel 依赖 | `sh docker/verify syntax`，PHP 8.3+ 批量检查，另查四个 shell 入口。提交前仍按改动范围跑下列检查。 |
| 新工作树还没装依赖 | `sh docker/verify worktree`，在临时副本里跑 offline，复用主工作树的依赖。 |
| 只改源码匹配、文案、离线逻辑 | `sh docker/verify` |
| 改数据库、路由、页面、后台写入 | `sh docker/verify ci` |
| 发布前、改多站汇总或建站导入 | `sh docker/verify release` |
| 只跑一个域的历史回归 | `sh docker/verify properties refunds`（选择词见 `docker/properties.py`） |

worktree 模式要求主工作树和当前目录的 composer.json、composer.lock 一致，且主工作树已安装的包名、版本和来源引用与锁文件完全匹配。普通安装校验运行和开发依赖，`--no-dev` 安装仅校验运行依赖。当前工作树中 Git 可见的检查输入（含未跟踪文件）和 Composer 加载配置会复制到临时目录。第三方包通过可写链接共享，检查期间不要更新依赖。此模式只用于可信的本地开发副本。依赖有变化时在当前工作树安装后跑 offline。CI 和发布照常独立安装。

## 复现完整 CI

先按 README 安装开发依赖并激活 Python 虚拟环境。工作流有两个独立任务，分别在干净检出中执行。开发任务 `boost` 执行 `composer --working-dir=laravel validate --strict`、安装开发依赖、`composer --working-dir=laravel check-platform-reqs` 和 `python3 docker/check-boost-mcp.py --require-dev`。常规任务 `forum` 使用不含开发包的安装；不要在正在使用 Boost 的工作树中切换依赖。

```sh
export XDEBUG_MODE=off TASKLESS_TELEMETRY_DISABLED=1
composer --working-dir=laravel install --no-dev --no-interaction --no-plugins --no-scripts --prefer-dist
./.taskless/bin/cli.mjs verify .taskless/rules/sg
./.taskless/bin/cli.mjs check --local
python3 docker/test-guidance.py
docker/verify ci
```

手动工作流将最后一步换为 `docker/verify release`。两级均重新运行离线检查；100 站演练包含每站 100 篇合成帖子、重复导入、迁移中断恢复、订单汇总、备份恢复及 HTTP 验证。不要把性能数据当成并发承诺。Xdebug 会限制深层 Markdown 回归的调用栈，按工作流关闭它。Python 不要启用 `-O` 或 `PYTHONOPTIMIZE`，否则断言不会执行。

Taskless 使用 Node.js 24 和 npm、仓库内 `.taskless/taskless.json`、`.taskless/bin/cli.mjs`、同目录的 `cli.lock.json` 和[本地指南](../../.taskless/skills/taskless/SKILL.md)。CLI 锁定 0.14.0。`--local` 选择静态规则，不负责禁止 npm 联网。离线时另设 `export npm_config_offline=true`，需要已就绪的 `.taskless/.cache/` 或 npm 缓存中完整的本平台锁定依赖（含 ast-grep、Vale 和 esbuild）。缺缓存时先报告，未经许可不联网、不初始化。全新环境首次运行启动器会使用 `npm ci`，不需要全局安装或登录。

## 补充检查

- 静态规则：`php docker/lint.php`，可带规则名只跑一项。
- 改了检查脚本本身：在副本里先制造一个目标错误，确认全量命令因此失败，再恢复并验证一个合法变化能通过。
- Laravel 知识库接口：装好 Laravel 依赖（两种模式均可）后跑 `php docker/check-knowledge.php`。它需要 `pdo_sqlite`。

`check-admin-fixtures.php` 会写库，只有隔离脚本调用它，离线循环会跳过。不要在演示环境单独跑。

## 在哪跑

- 有 Docker 时用隔离环境。脚本用随机项目、回环端口和新卷，退出时清理本轮资源，不碰现有业务库。
- 候选环境和隔离测试中，Web 和后台容器启动时每 250 毫秒检查一次，首次通过或满 3 秒后恢复平时的间隔。健康检查命令、超时和重试次数保持不变。已在 Docker Engine 29.1.3 和 Compose 2.40.3 上验证。
- Linux 用本机 `default`，macOS 默认 `desktop-linux`；隔离脚本也支持 `FORUM_TEST_CONTEXT` 指定脚本允许的本机 Colima 上下文。需支持 Compose `!override`、卷子路径和内联 Dockerfile。预备 `php:8.4-apache` 和 `mysql:5.7.44`（linux/amd64）；缺镜像时构建或拉取需要联网。
- 自动检查优先用 Ubuntu 环境，少用 GitHub 托管额度。完整 CI 的合同是 [.github/workflows/forum.yml](../../.github/workflows/forum.yml)，手动触发跑 release 级别。
- GitHub 上离线检查和各隔离套件并行执行。两轮 API 各用一台新机器，手动触发时先通过 10 站再演练 100 站。`forum` 汇总所有结果。单独复现某轮可用 `docker/verify isolated api-2`，本地全量命令仍按顺序执行。
- 各平台结果分开记。Mac 通过不能证明 Linux 通过，模拟支付不能证明真实支付。

## 证据对齐

一份结果能复用，前提是六项都对得上：任务、精确输入（含未跟踪文件）、基线、范围、平台、新鲜度。

- 输入变了，结果只算历史。改一行、加一个未跟踪文件，都要重跑受影响部分。
- 通过、失败、跳过、缺失四类分开数。缺失不是跳过，跳过不是通过。
- 只跑选中的检查时，只认选中部分。
- CI 中途的进度只能算临时状态。认最终退出码，并按顺序看日志有没有被跳过。
- 旧结果写清原时间和原范围，标为历史证据。

## 报告写法

每次交接写四项：

- **Outcome**：任务编号、要达到的状态。
- **Owner**：当前写者，是否独立验收。
- **Evidence**：命令、退出码、受测版本或文件数、平台、通过和失败的用例名、缺口。
- **Next**：下一步由谁做，前置条件是什么。

记录里不放密码、证书、邀请码和原始支付报文。
