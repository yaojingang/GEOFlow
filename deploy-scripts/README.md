# GEOFlow 部署脚本 / Deployment Scripts

这个目录用于存放 GEOFlow 的参考部署脚本，方便技术人员在常见云服务器、VPS、Docker 主机或面板服务器上快速完成环境自检和生产部署。

脚本默认走仓库现有的 `docker-compose.prod.yml` 生产链路，不绕开项目标准部署方式。

## 脚本清单

| 脚本 | 用途 |
| --- | --- |
| `geoflow-docker-deploy.sh` | 生产 Docker 首次空库一键部署脚本。会自检服务器、准备 `.env.prod`、部署 PostgreSQL、Redis、Web、App、常规队列、AI 质检队列、调度和 Reverb，并在最后执行健康检查。 |
| `geoflow-healthcheck.sh` | 部署后健康检查脚本。可单独检查全部必需容器、Laravel 健康端点和数据库连接。 |
| `start-docker-pull-tunnel.sh` | **本机 Mac**：SSH 反向隧道，把 Clash HTTP 代理暴露给 ECS。 |
| `pull-images-once-via-tunnel.sh` | **ECS 一次性拉镜像**：经隧道 + `skopeo`，**不重启 docker**，不影响运行中容器。 |
| `build-once-via-tunnel.sh` | **ECS 一次性 build**：临时代理仅作用于本次 `docker compose build`，**不重启 docker**。 |
| `sync-images-from-local.sh` | **本机 Mac**：本机 `docker pull` 后 `ssh docker load` 到 ECS，无需隧道、无需改 ECS Docker。 |

## 推荐服务器配置

测试最低配置：

- 2 核 CPU
- 2 GB 内存，建议额外配置 2 GB swap
- 20 GB 可用磁盘
- Ubuntu 22.04+ / Debian 12+ / Rocky Linux 9+ / Alibaba Cloud Linux 3+
- 可以稳定访问 Docker 镜像源、GitHub 和你配置的 AI API 服务商

正式生产建议：

- 2-4 核 CPU
- 4-8 GB 内存
- 40-80 GB SSD
- 使用 Nginx、Caddy、宝塔、1Panel、SLB 或 CDN 做 HTTPS 反向代理
- PostgreSQL 和 Redis 不直接暴露到公网

## 一键部署

仅在全新空数据库的服务器执行：

```bash
curl -fsSL https://raw.githubusercontent.com/yaojingang/GEOFlow/main/deploy-scripts/geoflow-docker-deploy.sh -o geoflow-docker-deploy.sh
bash geoflow-docker-deploy.sh
```

已有数据的实例禁止使用该脚本升级，也禁止滚动升级。请执行 `docs/deployment/DEPLOYMENT.md` 3.1 节的 down、停止并排空全部旧进程和在途请求、一次性确认、迁移、全量启动新版本、readiness、启用删除门禁流程。

脚本会要求确认：

- 对外访问的 `APP_URL`
- Web 端口，默认 `18080`
- Reverb 端口，默认 `18081`
- 后台入口路径，默认 `geo_admin`

部署完成后：

- 前台：`APP_URL`
- 后台：`APP_URL/geo_admin/login`
- 默认管理员：`admin`
- 初始密码：首次安装时随机生成，脚本结束时会打印读取命令

首次登录后请立即修改初始密码。

## 非交互部署

适合云服务器初始化脚本、镜像模板或 CI：

```bash
GEOFLOW_NONINTERACTIVE=1 \
GEOFLOW_APP_URL=https://example.com \
GEOFLOW_APP_DIR=/opt/geoflow \
GEOFLOW_WEB_PORT=18080 \
GEOFLOW_REVERB_PORT=18081 \
GEOFLOW_ADMIN_BASE_PATH=geo_admin \
bash geoflow-docker-deploy.sh
```

常用变量：

| 变量 | 默认值 | 说明 |
| --- | --- | --- |
| `GEOFLOW_REPO_URL` | `https://github.com/yaojingang/GEOFlow.git` | 源码仓库地址 |
| `GEOFLOW_BRANCH` | `main` | 部署分支 |
| `GEOFLOW_APP_DIR` | `/opt/geoflow` | 服务器部署目录 |
| `GEOFLOW_INSTALL_DOCKER` | `auto` | `1` 自动安装 Docker；`0` 缺少 Docker 时直接失败 |
| `GEOFLOW_DB_PASSWORD` | 随机生成 | PostgreSQL 密码 |
| `GEOFLOW_REDIS_PASSWORD` | 随机生成 | Redis 密码 |
| `GEOFLOW_TRUSTED_PROXIES` | 留空 | 反向代理、CDN、二级目录部署时填写实际代理 IP/CIDR |
| `GEOFLOW_SESSION_SECURE_COOKIE` | 根据 `APP_URL` 协议自动设置 | HTTPS 为 `true`；直接 HTTP 访问为 `false` |
| `GEOFLOW_SELF_DELETE` | `0` | 设置为 `1` 时，部署成功后删除当前执行的部署脚本 |

## 执行后自删除

如果你把部署脚本下载到临时目录，部署成功后希望自动删除它：

```bash
GEOFLOW_SELF_DELETE=1 bash geoflow-docker-deploy.sh
```

这个动作只会删除当前执行的脚本文件，不会删除已部署的 GEOFlow 源码目录。

## 手动健康检查

部署后、改域名、改 HTTPS 或改反向代理后，可以执行：

```bash
cd /opt/geoflow
bash deploy-scripts/geoflow-healthcheck.sh
```

## 一级目录部署

如果网站部署在一级目录下，例如：

```text
https://example.com/wiki
```

建议配置：

```env
APP_URL=https://example.com/wiki
TRUSTED_PROXIES=203.0.113.10
ADMIN_BASE_PATH=geo_admin
```

不要把 `ADMIN_BASE_PATH` 写成 `wiki/geo_admin`。一级目录应由反向代理处理，并透传：

```nginx
proxy_set_header X-Forwarded-Prefix /wiki;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_set_header X-Forwarded-Host $host;
```

## 注意事项

- 脚本是部署辅助工具，不替代服务器安全加固。
- 不要把 PostgreSQL 和 Redis 暴露到公网。
- 更新前请备份 `.env.prod`、`storage/` 和 PostgreSQL 数据。
- 如果大陆服务器拉取 Docker 镜像较慢，建议先在 Docker daemon 层配置稳定镜像源，再执行脚本。

---

This folder contains reference scripts for technical operators who want a faster, repeatable GEOFlow deployment path.

## Scripts

| Script | Purpose |
| --- | --- |
| `geoflow-docker-deploy.sh` | First install on a fresh empty production database. It checks the server, prepares `.env.prod`, deploys PostgreSQL, Redis, web, app, queue, scheduler and Reverb, then runs a healthcheck. |
| `geoflow-healthcheck.sh` | Post-deployment healthcheck. It validates Docker Compose services, the Laravel health endpoint and database connectivity. |

## Recommended Server Profile

Minimum for testing:

- 2 vCPU
- 2 GB RAM plus 2 GB swap
- 20 GB free disk
- Ubuntu 22.04+/Debian 12+/Rocky Linux 9+/Alibaba Cloud Linux 3+
- Stable outbound network access to Docker registry, GitHub and your AI provider APIs

Recommended for production:

- 2-4 vCPU
- 4-8 GB RAM
- 40-80 GB SSD
- Reverse proxy or cloud load balancer for HTTPS
- PostgreSQL and Redis ports not exposed to the public Internet

## One-Command First Install

On a fresh server with an empty database, run:

```bash
curl -fsSL https://raw.githubusercontent.com/yaojingang/GEOFlow/main/deploy-scripts/geoflow-docker-deploy.sh -o geoflow-docker-deploy.sh
bash geoflow-docker-deploy.sh
```

Do not use this script to upgrade an existing deployment, and do not perform a rolling upgrade. Follow the stopped-and-drained upgrade protocol in section 3.1 of `docs/deployment/DEPLOYMENT.md`.

The script will ask for:

- Public `APP_URL`
- Web port, default `18080`
- Reverb port, default `18081`
- Admin base path, default `geo_admin`

After deployment:

- Site: `APP_URL`
- Admin: `APP_URL/geo_admin/login`
- Default username: `admin`
- Initial password: generated on first install; the script prints the command to read it

Change the initial admin password immediately after first login.

## Non-Interactive Deployment

For CI, image templates or scripted server initialization:

```bash
GEOFLOW_NONINTERACTIVE=1 \
GEOFLOW_APP_URL=https://example.com \
GEOFLOW_APP_DIR=/opt/geoflow \
GEOFLOW_WEB_PORT=18080 \
GEOFLOW_REVERB_PORT=18081 \
GEOFLOW_ADMIN_BASE_PATH=geo_admin \
bash geoflow-docker-deploy.sh
```

Optional variables:

| Variable | Default | Description |
| --- | --- | --- |
| `GEOFLOW_REPO_URL` | `https://github.com/yaojingang/GEOFlow.git` | Source repository URL |
| `GEOFLOW_BRANCH` | `main` | Branch to deploy |
| `GEOFLOW_APP_DIR` | `/opt/geoflow` | Server installation directory |
| `GEOFLOW_INSTALL_DOCKER` | `auto` | `1` to install Docker automatically, `0` to fail if Docker is missing |
| `GEOFLOW_DB_PASSWORD` | random | PostgreSQL password |
| `GEOFLOW_REDIS_PASSWORD` | random | Redis password |
| `GEOFLOW_TRUSTED_PROXIES` | empty | Set to the actual proxy IP/CIDR for reverse proxy/CDN/subdirectory deployments |
| `GEOFLOW_SESSION_SECURE_COOKIE` | derived from `APP_URL` | `true` for HTTPS and `false` for direct HTTP access |
| `GEOFLOW_SELF_DELETE` | `0` | Set to `1` to remove the deployment script after a successful deployment |

## Self-Delete Mode

If you download the script to a temporary location and want it removed after deployment:

```bash
GEOFLOW_SELF_DELETE=1 bash geoflow-docker-deploy.sh
```

This only removes the executed script file. It does not remove the deployed GEOFlow source code.

## Manual Healthcheck

Run after DNS, HTTPS or reverse proxy changes:

```bash
cd /opt/geoflow
bash deploy-scripts/geoflow-healthcheck.sh
```

## Subdirectory Deployment

If the site is deployed under a first-level path, for example:

```text
https://example.com/wiki
```

Use:

```env
APP_URL=https://example.com/wiki
TRUSTED_PROXIES=203.0.113.10
ADMIN_BASE_PATH=geo_admin
```

Do not set `ADMIN_BASE_PATH=wiki/geo_admin`. The reverse proxy should strip or forward the prefix correctly and pass:

```nginx
proxy_set_header X-Forwarded-Prefix /wiki;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_set_header X-Forwarded-Host $host;
```

## Notes

- The scripts are references, not a replacement for server security hardening.
- Do not expose PostgreSQL or Redis to the public Internet.
- Keep `.env.prod`, `storage/`, and PostgreSQL data backed up before upgrades.
- If Docker image pulling is slow or unstable in mainland China, use the one-shot tunnel scripts below (no `docker restart`) or configure a registry mirror in `daemon.json`.

## 国内一次性拉镜像（不重启 Docker、不中断服务）

改 `/etc/systemd/system/docker.service.d/` 并 `systemctl restart docker` **会短暂影响所有容器**。推荐用下面两种方式之一：

### 方式 A：隧道 + skopeo（ECS 拉，走你本机网络）

**终端 1（Mac，保持不关）：**

```bash
REMOTE_PROXY_PORT=1080 LOCAL_PROXY_PORT=1082 \
ECS_HOST=ecs-user@you-ip \
bash deploy-scripts/start-docker-pull-tunnel.sh
```

**终端 2（ECS）：**

```bash
DOCKER_TUNNEL_PROXY_PORT=1080 bash deploy-scripts/pull-images-once-via-tunnel.sh --env-file .env.prod
DOCKER_TUNNEL_PROXY_PORT=1080 bash deploy-scripts/build-once-via-tunnel.sh --env-file .env.prod
sudo docker-compose --env-file .env.prod -f docker-compose.prod.yml up -d
```

- `skopeo` 只在本进程走 `HTTP_PROXY`，**不动 Docker daemon**
- `build-once-via-tunnel.sh` 用临时 `DOCKER_CONFIG`，仅本次 build 走代理
- `up -d` 若镜像已齐，通常不再拉取

### 方式 B：本机拉取 + 管道导入（更简单，不用隧道）

```bash
ECS_HOST=ecs-user@你的IP bash deploy-scripts/sync-images-from-local.sh
```

本机用 Clash 拉镜像，经 SSH `docker save | docker load` 灌进 ECS。ECS 零配置。

Apple Silicon 本机默认拉 `linux/amd64`（脚本已设 `DOCKER_PLATFORM=linux/amd64`）。
