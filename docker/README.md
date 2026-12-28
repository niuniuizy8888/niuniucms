# NiuNiuCMS Docker（PHP 8.5 + nginx + MySQL + Redis）

## 启动

```bash
cd /path/to/nncms
cp .env.example .env   # 改掉密码
docker compose up -d --build
```

打开 `http://127.0.0.1:8080/install.php`，数据库主机填 `db`。

## 国内镜像

```bash
PHP_IMAGE=docker.m.daocloud.io/library/php:8.5-fpm \
MYSQL_IMAGE=docker.m.daocloud.io/library/mysql:8.0 \
REDIS_IMAGE=docker.m.daocloud.io/library/redis:7-alpine \
docker compose up -d --build
```

若无 8.5：`PHP_IMAGE=php:8.4-fpm`。

## 注意

- 端口仅绑 `127.0.0.1:8080`
- `data`/`runtime`/`upload`/`plugins`/`template` 为命名卷，重建镜像不会丢失后台安装的插件和模板
- 因此新镜像自带的模板不会自动覆盖旧卷，升级内置模板的做法见 `.skills/部署与队列.md`
- 安装后后台轮换 `auth_key`，并设置 `site_host`
- 后台写请求会检查来源：经反向代理或其他域名访问后台时，该域名要能在 Host、`X-Forwarded-Host`、`site_host`/`allowed_hosts` 之一里对上，否则提交会被 403
- 通过非 80/443 端口访问（如 `127.0.0.1:8080`）时，站点地址（canonical、logo 链接等）默认不带端口；需要带端口时把 `127.0.0.1:8080` 写进 `site_host` 或 `allowed_hosts`
- 限流的出厂默认值在 `core/config/throttle.default.php`，要打进镜像；`core/config/domain.php`、`core/config/throttle.php` 是仓库模板，缺了也能运行（没有站群，限流用出厂默认值）

## Redis

- compose 自带 `redis` 服务，只在内部网络可见、不映射端口；app 与 worker 连同一个 Redis，worker 采集后清缓存，app 立即生效
- 连接地址由环境变量 `NN_REDIS_HOST`/`NN_REDIS_PORT`/`NN_REDIS_PASSWORD` 指定，覆盖站点配置里 redis 缓存层的地址，不改写 `config.php`；删掉这几个变量即恢复配置文件里的值
- 可在 `.env` 设 `NN_REDIS_PASSWORD`（建议，`openssl rand -hex 16`）和 `NN_REDIS_MAXMEMORY`（默认 `256mb`，满了按最近最少使用淘汰）
- 整页缓存只放内存层（不写 MySQL），所以没有 Redis 时整页缓存不生效；另外还要在配置里填 `site_host`（或 `allowed_hosts`），否则整页缓存同样关闭（防止随意编造的 Host 写爆缓存）
- Redis 停掉时站点照常运行，缓存退回 MySQL；第一次请求会多等约 1 秒，Redis 恢复后 30 秒内自动重连
- Redis 假死（端口连得上、但不回应）时，每次读最多等 1.5 秒就按停掉处理；要改就在 redis 缓存层的配置里加 `read_timeout`（秒，0.2～30），会话共用这个值
- 修改 Redis 密码后执行 `docker compose up -d` 时，旧容器可能在重建期间用旧密码连一次，Redis 层会暂停约 30 秒后自动恢复
