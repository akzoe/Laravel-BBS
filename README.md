# Laravel-BBS

[Laravel-BBS](https://github.com/akzoe/Laravel-BBS) 包含 PHP 论坛（`zhongkao/`）、Laravel 13 API（`laravel/src/`）、站点管理后台、平台后台和 Docker 隔离测试。可直接从本仓库构建，不需要相邻项目、站点 `.env` 或生产凭据。`laravel/artisan` 仅用于本地 Boost MCP，不是论坛的 Web 启动入口。

## 从干净检出开始

在仓库根目录执行。与 CI 对齐使用 PHP 8.3 CLI（DOM、mbstring、OpenSSL、PDO SQLite 等）、Composer 2、Python 3.12（含 venv）、Node.js 24 和 npm。完整集成检查还需要 Docker Engine 和 Compose v2，版本与镜像见[检查说明](Docs/build/checks.md)。

```sh
python3 -m venv tmp/venv
. tmp/venv/bin/activate
python3 -m pip install PyYAML==6.0.3
composer --working-dir=laravel install --no-interaction --no-plugins --no-scripts --prefer-dist
composer --working-dir=laravel check-platform-reqs
export XDEBUG_MODE=off TASKLESS_TELEMETRY_DISABLED=1
python3 docker/check-boost-mcp.py --require-dev
docker/verify offline
```

## 验证与运行

- [Taskless 与完整 CI 步骤](Docs/build/checks.md)：静态规则和输入变异检查应单独运行。`docker/verify ci` 运行离线检查、一次性论坛与候选环境、10 站演练；`docker/verify release` 在此基础上再跑 100 站。不部署、不用真实支付渠道。
- 本地开发：`docker/forum-local config` 校验配置，`docker/forum-local up` 构建并启动 `laravel-bbs-local`，执行迁移并装入演示数据。访问[中考站](http://127.0.0.1:18380/zhongkao/)、[摄影站](http://127.0.0.1:18380/sheying/) 和[平台](http://127.0.0.1:18381/)。用 `docker/forum-local status` 查看，`docker/forum-local down` 停止并保留卷。不要把演示环境用作生产环境。
- 候选环境：`docker/forum-candidate config` 只校验配置。其项目名为 `laravel-bbs-candidate`，默认回环端口为 18480/18481，不与开发环境共享卷。仅做演练时用 `docker/verify release`，无需启动常驻候选环境。

[构建与测试](Docs/build.md) · [API 规范](Docs/knowledge.openapi.yaml) · [Laravel Boost MCP](Docs/build/laravel-boost.md)

请勿提交站点 `.env`、数据库凭据或支付密钥。仓库公开不改变各组件原有的许可条款。
