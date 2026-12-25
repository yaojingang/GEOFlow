# GEOFlow Laravel 生产 Docker 部署

签名受管安装、自动迁移与蓝绿切换见 [联合部署操作指引](../blue-green-deployment-usage.md)。本文保留单套 Compose 的手动部署流程；历史安全迁移仍须停机排空。已完成安全基线和布局转换的实例，可在签名在线计划与兼容性检查通过后使用 updater 在线升级。

已有实例升级到 `v3.0.0`，请先阅读 [3.0 升级教程](GEOFLOW_V3_UPGRADE.md)，按当前部署方式选择路径。本文的首次安装步骤仅用于空库；升级时保留原数据库主版本、数据挂载与 `APP_KEY`。

本文对应仓库中的生产编排文件：

- `docker-compose.prod.yml`
- `docker/Dockerfile.prod`
- `docker/nginx/Dockerfile.prod`
- `docker/nginx/default.conf.template`
- `docker/entrypoint.prod.sh`
- `.env.prod.example`

## 1. 方案说明

生产环境推荐使用：

- `web`: `nginx`
- `app`: `php-fpm`
- `queue`: 到期发布、分发与默认任务；未启动 `generation-queue` 时兼做文章生成
- `generation-queue`: 文章、标题、专题生成与主题复刻，副本数由 `GEOFLOW_TASK_GENERATION_CONCURRENCY` 决定
- `knowledge-queue`: 知识库解析与向量化任务
- `scheduler`: `php artisan schedule:work`
- `reverb`: `php artisan reverb:start`
- `postgres`: PostgreSQL 16 + pgvector
- `redis`: Redis 8，启用 AOF 并挂载实例独立的数据目录

这套方案与当前开发用 `docker-compose.yml` 分离：

- 开发：`docker-compose.yml`，继续使用 `php artisan serve`
- 生产：`docker-compose.prod.yml`，改为 `nginx + php-fpm`

## 1.1 一键部署脚本

一键部署脚本仅用于全新、空数据库安装。如果希望在常见云服务器、VPS 或面板服务器上先做环境自检，再自动完成首次生产 Docker 部署，可以使用仓库中的参考脚本：

```bash
curl -fsSL https://raw.githubusercontent.com/yaojingang/GEOFlow/main/deploy-scripts/geoflow-docker-deploy.sh -o geoflow-docker-deploy.sh
bash geoflow-docker-deploy.sh
```

脚本会完成：

- 检查 CPU、内存、磁盘、Docker、Docker Compose 与端口占用
- 克隆或更新 GEOFlow 源码
- 生成 `.env.prod` 并写入生产默认配置
- 启动 PostgreSQL、Redis、Nginx、PHP-FPM、队列、调度和 Reverb
- 执行迁移、写入默认管理员、清理并重建 Laravel 缓存
- 调用 `deploy-scripts/geoflow-healthcheck.sh` 做部署后自检

如需部署成功后删除临时脚本，可使用：

```bash
GEOFLOW_SELF_DELETE=1 bash geoflow-docker-deploy.sh
```

完整变量说明见 `deploy-scripts/README.md`。

本节一键脚本仅用于空库首次安装。已有数据实例使用本手动流程时，完整执行 3.1 节的停机排空协议；受管实例按联合部署指引选择签名策略。

## 2. 准备环境文件

```bash
cp .env.prod.example .env.prod
vi .env.prod
```

至少确认这些值：

```env
APP_URL=https://your-domain.com
SESSION_SECURE_COOKIE=true
TRUSTED_PROXIES=203.0.113.10
APP_KEY=base64:replace-with-generated-key

DB_DATABASE=geo_flow
DB_USERNAME=geo_user
DB_PASSWORD=change-this-password

REDIS_PASSWORD=
WEB_PORT=18080
REVERB_HOST=your-domain.com
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_ALLOWED_ORIGINS=your-domain.com
```

说明：

- `APP_KEY` 可留空：应用容器启动时会 `key:generate` 写回 `.env.prod`（可写挂载）；也可在宿主机执行 `php artisan key:generate --show` 后粘贴。
- `SESSION_SECURE_COOKIE` 必须与访问协议一致：HTTPS 使用 `true`，直接通过 `http://IP:端口` 访问使用 `false`，否则浏览器不会回传登录 Cookie。
- `TRUSTED_PROXIES` 在直连部署中留空；反向代理、CDN、负载均衡或一级目录部署填写实际代理 IP/CIDR。避免使用 `*`，否则直连客户端可伪造转发地址并绕过按 IP 的登录限流。
- 如果部署在任意一级目录下，例如外部访问路径是 `/wiki`、`/docs`、`/site`，不要把目录写进 `ADMIN_BASE_PATH`；应由反向代理透传 `X-Forwarded-Prefix`，后台路径仍保持 `ADMIN_BASE_PATH=geo_admin`。
- 使用仓库根目录 `docker-compose.yml` 作为内层网关时，还需在 `.env` 中设置固定前缀，例如 `GEOFLOW_FORWARDED_PREFIX=/wiki`。内层 Nginx 会用该值覆盖请求头，避免客户端伪造公开路径。此前仅依赖外层代理传入 `X-Forwarded-Prefix` 的实例，升级后应先补充此变量，再重建 `web` 容器。
- 使用城市分站时，把泛域名写入 `GEOFLOW_NGINX_CITY_SUBSITE_WILDCARDS`，例如 `*.city.your-domain.com`，再执行 `$COMPOSE_PROD up -d web`。未设置时，内层 Nginx 会直接断开分站域名的请求。
- `AUTO_MIGRATE=true` 由生产 `init` 服务执行迁移；常驻服务不接收 `.env.prod` 作为容器环境变量，重启时不会重复初始化。
- `AUTO_INSTALL_ONCE=true` 由生产 `init` 服务在迁移后运行 `php artisan geoflow:install`；该命令只在空库首次安装时执行安装填充，旧库只补初始化标记。
- 生产镜像不会在启动时执行 `composer install`
- **`postgres` / `redis` 凭据**：`docker-compose.prod.yml` 中 postgres 使用 `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` 映射为官方镜像的 `POSTGRES_*`；redis 使用 `REDIS_PASSWORD`；值均由 Compose 插值（推荐 `--env-file .env.prod`），与 Laravel 的 `DB_*` 同源、不重复定义。
- **建议仍使用 `--env-file .env.prod`**：便于插值 `WEB_PORT`、`POSTGRES_DATA_DIR` 等与根目录 `.env` 对齐；若曾用错误密码初始化过 Postgres，须删掉 `POSTGRES_DATA_DIR` 对应数据目录后再启动。

## 3. 启动步骤

下文统一使用前缀（请原样复制）：

```bash
export COMPOSE_PROD='docker compose --env-file .env.prod -f docker-compose.prod.yml'
```

已有实例首次采用 `REDIS_DATA_DIR` 挂载时，先完成 [3.2 节的数据迁移](#32-首次启用-redis-持久化目录)，再执行启动或升级命令。空宿主机目录会遮住旧容器的 `/data`。

首次部署建议按以下顺序：

```bash
$COMPOSE_PROD build
$COMPOSE_PROD up -d postgres redis
$COMPOSE_PROD up -d init
$COMPOSE_PROD up -d --wait ai-quality-deadlines-queue
$COMPOSE_PROD up -d --remove-orphans app web queue ai-quality-queue ai-quality-backfill-queue ai-quality-deadlines-queue ai-optimization-queue knowledge-queue scheduler reverb generation-queue
```

`init` 服务会把 `GEOFLOW_SECURITY_FRESH_INSTALL_CONFIRMED=true` 仅注入该一次性容器。迁移只在单一 fresh migration batch 且业务表为空时接受此标志；已有部署仍需下一节的 drain confirmation。

### 3.1 受管图片删除升级门禁

升级到包含 `images.managed_path_hash` 的版本时，先保持 `GEOFLOW_MANAGED_IMAGE_DELETION_ENABLED=false`。已有数据或既有迁移历史的数据库必须使用 down → stop/drain → one-time confirmation → migrate → start-new → readiness → up → enable 的顺序。迁移会在任何 schema 变更前检查 `GEOFLOW_SECURITY_UPGRADE_DRAIN_CONFIRMED=true`；未确认时会安全终止。全新空库使用 init 服务限定作用域的 `GEOFLOW_SECURITY_FRESH_INSTALL_CONFIRMED=true`。

包含本节历史安全迁移的升级必须停机排空；滚动升级、migration-first 和首次安装脚本均无法覆盖已通过旧版空 replay 检查的在途请求。一次性确认仅表示运维人员已经完成排空，不会自动停止进程。

```bash
# 1. 先进入维护模式，再停止入口和所有旧版常驻进程。
$COMPOSE_PROD exec app php artisan down
# 旧版本可能没有后两项服务，先确认存在再停止，避免整条命令因未知服务而失败。
if $COMPOSE_PROD config --services | grep -qx ai-quality-deadlines-queue; then
  $COMPOSE_PROD stop ai-quality-deadlines-queue
fi
if $COMPOSE_PROD config --services | grep -qx generation-queue; then
  $COMPOSE_PROD stop generation-queue
fi
$COMPOSE_PROD stop web queue ai-quality-queue ai-quality-backfill-queue ai-optimization-queue knowledge-queue scheduler reverb
docker stop --time 900 geoflow-system-update-queue-prod 2>/dev/null || true

# 2. 等待负载均衡连接、PHP 请求、队列任务和调度任务全部结束；确认零在途后停止 app。
# 请使用平台连接数、进程列表和队列监控完成确认。
$COMPOSE_PROD stop app

# 3. 仅在确认全部旧进程和在途请求已排空后，临时修改 .env.prod：
# GEOFLOW_SECURITY_UPGRADE_DRAIN_CONFIRMED=true
# GEOFLOW_MANAGED_IMAGE_DELETION_ENABLED=false

# 4. 首次新增 Redis 挂载时，先完成 3.2 节的数据迁移；再构建镜像并执行应用迁移。
$COMPOSE_PROD build
$COMPOSE_PROD up -d postgres redis
$COMPOSE_PROD up init

# 5. 迁移成功后立即将一次性确认恢复为 false。先保持入口和常驻队列停止，执行三层召回回填：
# GEOFLOW_SECURITY_UPGRADE_DRAIN_CONFIRMED=false
$COMPOSE_PROD run --rm app php artisan geoflow:backfill-ai-quality-retrieval --dry-run
$COMPOSE_PROD run --rm app php artisan geoflow:backfill-ai-quality-retrieval
$COMPOSE_PROD run --rm app php artisan geoflow:backfill-ai-quality-retrieval --dry-run

# 6. 最后一次 dry-run 的 tasks、tasks_deferred、checks、checks_staled、sources、knowledge_bases、
# readiness_projections、atomic_fact_counts 必须全部为 0，再启动全部新版本进程。
$COMPOSE_PROD up -d --wait ai-quality-deadlines-queue
$COMPOSE_PROD up -d --remove-orphans app web queue ai-quality-queue ai-quality-backfill-queue ai-quality-deadlines-queue ai-optimization-queue knowledge-queue scheduler reverb generation-queue

# 7. 回填并检查受管图片身份；remaining、terminal、registry_failed 必须都为 0。
$COMPOSE_PROD run --rm app php artisan geoflow:managed-images:readiness

# 8. 运行只读安全审计，并逐项处理或确认 finding。
$COMPOSE_PROD run --rm app php artisan geoflow:security-audit

# 9. 退出维护模式并恢复流量。
$COMPOSE_PROD exec app php artisan up
```

三层召回回填会在行锁内补齐知识库正文摘要、切片服务代次、原子事实数量、任务召回模式和历史质检来源账本。缺少可用切片的历史任务会计入 `tasks_deferred` 并保留空召回模式；缺少可验证召回依据的历史发布门禁结果会转为 `stale`，等待新版本重新质检。出现 `tasks_deferred` 时，保持维护模式，先修复对应知识库的切片同步，再重复执行实际回填和 dry-run。最终校验未全部归零时停止发布，不恢复入口流量。

知识索引发布还需要确认 `knowledge-queue` 已完全排空。新版本会为每次索引流水线冻结 Embedding profile 与配置 revision；升级前已序列化、缺少该快照的旧任务会以 `knowledge_embedding_profile_incompatible` 终止。运维人员应在新版本中从知识库管理页重新发起更新切片，禁止直接重放旧任务 payload。PostgreSQL 环境的发布门禁需额外验证 pgvector 查询只读取当前 serving generation 且逐行匹配 model、provider、dimensions、profile version 和 profile digest。回滚到旧版 255 字符 provider 列前，需检查并缩短或清理 `knowledge_bases.chunk_embedding_provider`、`knowledge_chunks.embedding_provider` 和 `knowledge_chunk_sync_rows.embedding_provider` 中超过 255 字符的值；迁移检测到长值时会以 `knowledge_embedding_provider_downsize_blocked` 中止回滚。

readiness 命令会回填已有图片路径哈希，并在路径锁内对账注册表、文件状态和内容哈希。永久无效的历史路径会保留稳定终态哈希，并计入 `terminal`；文件缺失、身份不一致或无法安全读取会计入 `registry_failed`。确认输出表格的 `remaining`、`terminal`、`registry_failed` 都为 `0`，再运行 `geoflow:security-audit`。该审计命令严格只读，不回填哈希、不修改数据库、不访问 HTTP/DNS，也不启动外部进程。人工可读模式和 JSON 模式使用相同 finding 集合：

```bash
# 人工检查
$COMPOSE_PROD run --rm app php artisan geoflow:security-audit

# 自动化检查；JSON schema_version 固定为 1
$COMPOSE_PROD run --rm app php artisan geoflow:security-audit --json
```

退出码 `0` 表示没有 finding；退出码 `1` 表示发现问题、需要复核的私网出站例外，或审计无法安全完成。JSON 包含 `schema_version`、`status`、按 severity 汇总的 `summary` 和按稳定 code 排序的 `findings`，不会输出路径、URL、token、owner 或哈希原文。该命令用于 GEOFlow 运行数据与安全配置检查，依赖漏洞检查仍需单独执行 `composer audit`。

部署配置检查使用独立选项，不影响上述默认审计的结果和退出码：

```bash
$COMPOSE_PROD run --rm app php artisan geoflow:security-audit --config
```

`--config` 会额外检查调试模式、示例文件中公开的数据库和 Reverb 密钥、会话 Cookie 的 Secure 标记、信任全部来源的代理配置，以及仍在使用的默认管理员密码。

公网入口只转发浏览器使用的 `/reverb/app/`，不再转发 Reverb 的服务端管理接口 `/reverb/apps/`。环境文件缺少 `REVERB_BROADCAST_HOST` 时，服务端广播会走公网域名并失败；升级前请参照 `.env.prod.example` 补齐 `REVERB_BROADCAST_HOST`、`REVERB_BROADCAST_PORT` 和 `REVERB_BROADCAST_SCHEME`。

完成审计处理，再次确认运行中的容器全部来自新镜像，然后将 `GEOFLOW_MANAGED_IMAGE_DELETION_ENABLED=true` 写入生产环境配置，并重新创建会执行图片清理的新版本进程：

```bash
$COMPOSE_PROD up -d --force-recreate app queue ai-quality-queue ai-quality-backfill-queue ai-quality-deadlines-queue knowledge-queue scheduler generation-queue
```

门禁关闭或回填未完成时，数据库记录仍可删除，物理图片文件会安全保留并记录清理失败日志。

以下单条命令仅适用于全新空库安装。已有数据的升级执行它会触发安全迁移门禁；不要通过预设一次性确认绕过停机排空流程：

```bash
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d --remove-orphans --build
```

但第一次部署仍建议先观察 `init` 是否完成迁移。

### 3.2 首次启用 Redis 持久化目录

`docker-compose.prod.yml` 和 `docker-compose.prebuilt.yml` 将 `${REDIS_DATA_DIR:-./docker-data/prod/redis}` 挂载到 Redis 的 `/data`。每套实例使用独立目录。全新安装可以直接使用空目录；已有实例首次增加该挂载时，需要将旧 `/data` 中的 RDB、AOF 文件及其子目录一起迁入。仅复制单个 AOF 文件可能遗漏 Redis 多段 AOF 的 manifest 或基础文件。

本次只迁移存储位置，保持原 Redis 镜像版本、密码、Compose 项目名和应用配置。预构建部署将 `COMPOSE_PROD` 中的文件名换成 `docker-compose.prebuilt.yml`，保留实际使用的 `-p` 项目名及其他覆盖文件。以下命令在仓库根目录的独立 Bash 会话中执行；任何一步失败都应停止，保持应用停机并检查原因。

1. 按 3.1 节步骤 1、2 进入维护模式，停止所有入口、Worker、调度器和应用进程，确认没有在途写入。此时保留旧 Redis 容器，暂不执行 `up`、`down`、`rm` 或卷清理。
2. 记录旧容器，保存快照并停止 Redis，然后复制完整数据。命令通过容器内的 `REDIS_PASSWORD` 完成认证，密码不会出现在命令参数中。

```bash
set -eu
REDIS_OLD_CONTAINER=$($COMPOSE_PROD ps -q redis)
test -n "$REDIS_OLD_CONTAINER"
REDIS_DATA_PATH=$($COMPOSE_PROD config --format json | python3 -c 'import json,sys; c=json.load(sys.stdin); print(next(v["source"] for v in c["services"]["redis"]["volumes"] if v["target"] == "/data" and v["type"] == "bind"))')
test -n "$REDIS_DATA_PATH"
test "$REDIS_DATA_PATH" != /
mkdir -p ./docker-data/redis-backups
REDIS_MIGRATION_BACKUP=$(mktemp -d ./docker-data/redis-backups/before-bind.XXXXXX)

docker exec "$REDIS_OLD_CONTAINER" sh -c 'if [ -n "${REDIS_PASSWORD:-}" ]; then export REDISCLI_AUTH="$REDIS_PASSWORD"; fi; exec redis-cli -e SAVE'
docker exec "$REDIS_OLD_CONTAINER" sh -c 'if [ -n "${REDIS_PASSWORD:-}" ]; then export REDISCLI_AUTH="$REDIS_PASSWORD"; fi; exec redis-cli -e INFO keyspace' > "$REDIS_MIGRATION_BACKUP/keyspace.before"
docker stop --time 60 "$REDIS_OLD_CONTAINER"
mkdir "$REDIS_MIGRATION_BACKUP/data"
docker cp "$REDIS_OLD_CONTAINER:/data/." "$REDIS_MIGRATION_BACKUP/data/"

mkdir -p "$REDIS_DATA_PATH"
REDIS_DATA_PATH=$(cd "$REDIS_DATA_PATH" && pwd -P)
test "$REDIS_DATA_PATH" != /
REDIS_EXISTING_ENTRY=$(find "$REDIS_DATA_PATH" -mindepth 1 -maxdepth 1 -print -quit)
test -z "$REDIS_EXISTING_ENTRY"
cp -a "$REDIS_MIGRATION_BACKUP/data/." "$REDIS_DATA_PATH/"
```

目标目录必须为空。已有文件时，先核实其来源，选择新的实例专用目录并修改 `REDIS_DATA_DIR`，再重新解析 `REDIS_DATA_PATH`；保留两份已有数据。备份位于 Git 忽略的 `docker-data` 下，应按生产数据的权限和备份策略保管。确认复制成功后再重建 Redis；应用和所有写入进程继续保持停止。

3. 启动使用新挂载的 Redis，检查健康状态、数据和持久化状态。

```bash
$COMPOSE_PROD up -d --wait --wait-timeout 60 --no-deps redis
$COMPOSE_PROD ps redis
$COMPOSE_PROD exec -T redis sh -c 'if [ -n "${REDIS_PASSWORD:-}" ]; then export REDISCLI_AUTH="$REDIS_PASSWORD"; fi; exec redis-cli -e PING'
$COMPOSE_PROD exec -T redis sh -c 'if [ -n "${REDIS_PASSWORD:-}" ]; then export REDISCLI_AUTH="$REDIS_PASSWORD"; fi; exec redis-cli -e INFO keyspace' > "$REDIS_MIGRATION_BACKUP/keyspace.after"
$COMPOSE_PROD exec -T redis sh -c 'if [ -n "${REDIS_PASSWORD:-}" ]; then export REDISCLI_AUTH="$REDIS_PASSWORD"; fi; exec redis-cli -e INFO persistence'
```

确认返回 `PONG`、`aof_enabled:1`、`aof_last_write_status:ok`，并对照 `keyspace.before`、`keyspace.after` 及迁移前的队列监控核对各库键数和待处理任务。自然过期的键可能减少，需要区分预期过期与数据缺失。确认目标目录已有 AOF 文件后，继续原升级流程；应用就绪检查通过后再恢复入口和 Worker。

4. 若 Redis 无法启动或核验不符，保持写入进程停止，保存新目录和日志。停止新 Redis，在 `.env.prod` 中将 `REDIS_DATA_DIR` 指向另一个空恢复目录，将保留的完整 `data/` 复制进去，使用原 Redis 镜像重新启动并重复核验。核验通过前持续维护模式。新实例一旦恢复写入，旧快照就不再包含最新数据，此时应先另做最新备份和恢复评估。

## 4. 访问方式

- 前台与后台统一从 `web`（Nginx）进入
- 站点：`http://服务器IP:${WEB_PORT}` 或你的反向代理域名
- 后台：`/geo_admin/login`（或你的 `ADMIN_BASE_PATH`）
- Reverb：通过主站 Nginx 的 `/reverb` 入口访问，生产 Compose 不发布 Reverb 容器端口

### 默认管理员（首次安装）

生产 `docker-compose.prod.yml` 的 **`init`** 服务会在迁移完成后执行 `php artisan geoflow:install`。该命令只在空库首次安装时写入默认管理员；如果检测到已有业务数据但没有安装标记，只会补写标记并跳过填充，避免重启、重构或拉取新代码后污染线上网站设置、广告、提示词、分类和文章。常驻的 `app`、`queue`、`scheduler`、`reverb` 服务不会自动 seed。

```bash
# 如果你没有使用 compose 的 init 服务，可在迁移成功后执行首次安装命令：
docker compose --env-file .env.prod -f docker-compose.prod.yml run --rm app php artisan geoflow:install
```

账号由 `Database\Seeders\AdminUserSeeder` 在首次空库安装时写入：只在目标用户名不存在时创建，**重复执行不会覆盖**已存在账号的用户名、邮箱或密码。正式安装流程不调用 `FrontendDemoSeeder`，也不会写入前台演示分类、文章或站点设置。

### AI 工作台系统知识同步

首次空库执行 `geoflow:install` 时会创建 AI 工作台系统知识正文。新版本部署完成迁移后，还需要显式同步当前官方正文和 24 张私有知识截图：

```bash
docker compose --env-file .env.prod -f docker-compose.prod.yml run --rm app \
  php artisan geoflow:sync-system-knowledge --key=ai_workspace_manual --media
```

该命令可以重复执行。已由管理员二次编辑的正文会继续保留；官方版本、健康状态和可采用更新会显示在知识库详情。命令返回失败时停止该次发布验收，检查随包 Markdown、图片清单、文件哈希、私有存储写权限和 knowledge 队列。同步成功后验证系统知识库不可删除、问答包含参考章节、相关入口遵循当前后台前缀，并分别测试带图与纯文字回答。

| 项目 | 值 |
|------|-----|
| 用户名 | `GEOFLOW_ADMIN_USERNAME`，默认 `admin` |
| 密码 | 生产环境请设置 `GEOFLOW_ADMIN_PASSWORD`；若留空且账号尚不存在，首次安装会生成一次性随机密码并输出到初始化日志 |

登录地址：站点根 URL + `/geo_admin/login`（默认；若改过 `ADMIN_BASE_PATH` 则把 `geo_admin` 换成你的前缀）。账号已存在时，重复执行安装命令不会重新生成或打印密码。**上线后请立即修改默认或初始化生成的密码。**

### 启用 AI 管家运行时

`harness` 服务默认空闲。未启用时，AI 工作台使用内置的问答流程。启用步骤：

1. 在 `.env.prod` 中填写下面四项。第一项是 AI 工作台的总开关，已经启用的不用改。`GEOFLOW_AI_HARNESS_SECRET` 使用 `openssl rand -hex 32` 生成的随机值，应用和 `harness` 读取同一项。

   ```dotenv
   GEOFLOW_AI_WORKSPACE_RUNTIME_ENABLED=true
   GEOFLOW_AI_HARNESS_ENABLED=true
   GEOFLOW_AI_HARNESS_URL=http://harness:3081
   GEOFLOW_AI_HARNESS_SECRET=replace-with-random-value
   ```

2. 重新创建应用和运行时，让新配置生效：

   ```bash
   $COMPOSE_PROD up -d --force-recreate app harness
   $COMPOSE_PROD logs --tail 5 harness
   ```

   日志出现 `listening on http://0.0.0.0:3081` 表示已启动，出现 `standing by idle` 表示没有读到密钥。

3. 确认后台至少有一个已启用并通过普通文本检测的对话模型，再到 AI 工作台提问，确认能够回答。

应用只对 `GEOFLOW_AI_HARNESS_URL` 指定的地址和端口放行内网访问，不需要把它写入 `GEOFLOW_OUTBOUND_PRIVATE_TARGETS`。`harness` 通过 `web` 容器的 8081 端口回调应用，这个端口只在容器网络内使用，不要发布到宿主机。

### 初始化数据维护规则

后续新增必要的默认站点配置、默认提示词、默认渠道或默认模板时，必须接入 `php artisan geoflow:install` 的首次空库安装路径，或通过明确的手动修复命令执行。演示分类和演示文章只允许在测试环境显式调用专用 Seeder。不要把用户可修改的数据放到常规容器启动、迁移或每次升级都会自动执行的 seed 流程里，避免覆盖线上用户配置。

## 5. 关键差异

### 当前开发 Docker

- `php:8.4-cli-bookworm`
- `php artisan serve`
- 允许运行时 `composer install`
- 默认 `AUTO_MIGRATE=true`

### 当前生产 Docker

- `php:8.4-fpm-bookworm`
- `nginx` 直接服务静态文件，PHP 交给 `php-fpm`
- 依赖在构建期安装完成
- 通过 `docker/entrypoint.prod.sh` 执行可选的等待数据库、迁移、`php artisan optimize`

## 6. 运维建议

- 不要对外暴露 `postgres` / `redis`
- 建议在反向代理层只公开 `80/443`
- 若更新了 PHP 代码，因 OPcache `validate_timestamps=0`，请重新构建镜像
- 修改 `.env.prod` 后，执行：

```bash
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d
```

该命令仅用于没有代码、镜像或数据库迁移变化的配置重建。已有部署的代码更新统一执行 3.1 节的停机排空协议。

- 全新空库需要手动跑迁移时，可把 fresh-install intent 限定在该一次性容器：

```bash
docker compose --env-file .env.prod -f docker-compose.prod.yml run --rm \
  -e GEOFLOW_SECURITY_FRESH_INSTALL_CONFIRMED=true \
  -e AUTO_MIGRATE=true \
  -e AUTO_OPTIMIZE=false \
  app php artisan about
```

或直接执行：

```bash
docker compose --env-file .env.prod -f docker-compose.prod.yml run --rm \
  -e GEOFLOW_SECURITY_FRESH_INSTALL_CONFIRMED=true \
  app php artisan migrate --force
```

已有部署不得使用上述 fresh-install 命令；手动迁移也必须先完成 3.1 节的 down、停止排空和 drain confirmation。

### 任务并发与扩容

排队记录保存在数据库 `task_runs`，只有拿到名额的执行才写入 Redis。到期发布和分发由 `queue` 处理，生成由 `generation-queue` 处理，两者互不等待。

| 变量 | 默认 | 作用 |
| --- | --- | --- |
| `GEOFLOW_TASK_GENERATION_CONCURRENCY` | `2` | 同时生成的文章数，也是 `generation-queue` 的副本数 |
| `GEOFLOW_TASK_GENERATION_MODEL_CONCURRENCY` | `2` | 单个 AI 模型的同时生成数，最大 32，不要超过供应商允许的并发 |
| `GEOFLOW_TASK_RETRY_MAX_SECONDS` | `1800` | 普通失败的最长重试间隔 |
| `GEOFLOW_TASK_THROTTLE_MAX_WAIT_SECONDS` | `21600` | 持续限流时的最长等待，超过后按失败处理 |
| `GENERATION_QUEUE_CONTAINER_MEMORY_LIMIT` | `384m` | 每个 `generation-queue` 副本的内存上限 |

调整并发后执行 `$COMPOSE_PROD up -d`，使副本数和准入上限同时生效。内存紧张的服务器可设为 `1`。

从没有 `generation-queue` 的版本升级时，不修改启动命令也能继续运行：系统检测不到该服务时，生成任务自动交给原有 `queue` 执行，同一时刻仍只生成一篇，发布最多等待这一篇完成。启动 `generation-queue` 后约 30 秒内自动切换，排队中的任务不需要重新提交。停用 `generation-queue` 后，约 18 分钟内自动改由 `queue` 处理，遗留的消息会一并移过去。

## 7. 回滚与更新

已有单套 Compose 部署使用本手动流程更新时，执行 3.1 节；签名受管实例按联合部署指引执行预检后选择策略。`git pull` 与镜像构建应放在停机排空流程内，禁止用 `git pull` → `build` → `up -d` 直接替代该流程。

回滚：

- 切回目标 commit / tag
- 先确认目标版本与当前数据库 schema 兼容
- 使用与 3.1 节相同的停机排空边界重建并启动目标版本
- 目标版本没有 `generation-queue` 时，用目标版本执行一次下面的命令，处理留在 `geoflow-generation` 中的专题批次、专题生成和企业知识草稿。旧版本不消费这个队列，不执行时它们会一直停在排队状态

```bash
$COMPOSE_PROD run --rm --no-deps queue php artisan queue:work redis --queue=geoflow-generation --stop-when-empty --tries=1 --timeout=930
```

文章任务不受影响：旧版本会在 12 分钟内自动补投等待中的执行。

## 8. 原理说明

- 静态文件：由 `web` 容器中的 Nginx 直接返回
- PHP 请求：Nginx 通过 FastCGI 转发给 `app:9000`
- Laravel 代码执行：由 `php-fpm` 进程解析并运行 `public/index.php`

## 9. 构建时拉取基础镜像失败（`not found` / `could not fetch content descriptor`）

若日志类似 `FROM php:8.4-fpm-bookworm` 或某层 `application/vnd.oci.image.layer...` **`from remote: not found`**，多为**仓库侧或镜像加速与 manifest 不一致**，而非项目 Dockerfile 写错。

建议按顺序尝试：

1. **直接重试** `docker compose --env-file .env.prod -f docker-compose.prod.yml build`（偶发 Hub 或链路问题）。
2. **单独拉基础镜像**，确认是拉取问题还是仅 BuildKit 缓存问题：
   `docker pull php:8.4-fpm-bookworm`
   若此处同样 `not found`，说明当前访问的 registry/加速源缺层，需换源或直连。
3. **检查本机 `/etc/docker/daemon.json` 的 `registry-mirrors`**：部分公共加速源对 `docker.io` 层同步不完整，可**暂时注释镜像加速**后重启 Docker，再 `docker pull` / `build`；或换成你环境稳定可用的镜像源策略。
4. **清理构建缓存后再构建**：
   `docker builder prune -f`
   必要时再 `docker system prune`（注意会删掉未使用镜像，执行前自行确认）。

仍失败时，把 **`docker pull php:8.4-fpm-bookworm` 的完整输出**与 **`daemon.json` 中与 registry 相关的配置**（可打码）一并排查网络与镜像源。
