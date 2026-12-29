# Laravel-BBS

多站点论坛，包含 PHP 论坛页面、Laravel API、站点管理后台和 Docker 隔离测试。

## 验证

使用 PHP 8.3、Composer、Python 3 和 PyYAML。完整集成测试还需要 Docker Compose。

```sh
composer --working-dir=laravel install --no-dev --no-plugins --no-scripts
docker/verify offline
docker/verify ci
```

[构建与测试](Docs/build.md) · [API 规范](Docs/knowledge.openapi.yaml) · [可选的 Laravel Boost 开发工具](Docs/build/laravel-boost.md)

请勿提交站点 `.env`、数据库凭据或支付密钥。仓库公开不改变各组件原有的许可条款。
