# GEOFlow 3.3.1 升级说明

简体中文 | [English](GEOFLOW_V3_3_1_UPGRADE_en.md)

3.3.1 是安全与稳定性更新，建议所有站点升级。`3.3.0` 没有单独发布，其内容包含在本版本中。从 3.2.1 升级执行 11 项新增迁移，从 3.3.0 源码升级执行 5 项，均使用维护窗口。

## 选择路径

| 当前部署 | 操作 |
|---|---|
| 首次安装 | 校验源码 ZIP，按[生产部署](DEPLOYMENT.md)初始化空库 |
| 标准 Docker 3.2.1，或由 3.3.0 源码部署 | 按下文人工维护升级 |
| 已由 Updater 管理的 3.2.1 | 等待配套的签名更新。Updater 0.5.0 的编排不包含本版本新增的服务，不要用下文步骤直接修改受管实例 |
| 更早版本 | 先按 [3.2.1 升级说明](GEOFLOW_V3_2_1_UPGRADE.md)核对 Redis 持久化和备份，再在独立环境验证迁移与恢复 |

## 升级前检查

1. 备份 PostgreSQL、Redis 完整 `/data`、整个 `storage/`、自定义模板、`.env.prod`、原镜像和 compose 文件。保留原 `APP_KEY`。先在独立环境恢复一份备份并确认可以登录。
2. 检查 `.env.prod`。3.2.1 的示例文件已包含下面三项，更早版本留下的配置可能没有。缺少时，任务和 AI 工作台的实时更新会失效，页面不会提示。

   ```dotenv
   REVERB_BROADCAST_HOST=reverb
   REVERB_BROADCAST_PORT=18080
   REVERB_BROADCAST_SCHEME=http
   ```

3. 检查数据库口令和 Reverb 密钥。仍在使用示例文件中 `DB_PASSWORD`、`REVERB_APP_SECRET` 的站点，按[更换示例口令](#更换示例口令)处理。
4. 按服务器内存决定生成并发。`generation-queue` 默认 2 个副本，每个常驻约 90 MB、上限 384 MB。内存紧张时在 `.env.prod` 中设置 `GEOFLOW_TASK_GENERATION_CONCURRENCY=1`。

## 标准 Docker 人工维护升级

旧部署目录保持不变，在新目录解压 3.3.1，把原 `.env.prod` 和 compose 覆盖文件复制过来。`POSTGRES_DATA_DIR` 和 `REDIS_DATA_DIR` 使用绝对路径，避免新目录的相对路径指向空数据库。`storage/` 按相对路径挂载，需要在停机后复制到新目录，否则上传的图片和文件会丢失。

1. 在**旧部署目录**停止服务。先进入维护模式，再停止入口和后台进程，等待在途请求和任务结束后停止应用。

   ```bash
   GEOFLOW_COMPOSE_PROJECT=existing-instance-project
   dc() { docker compose --env-file .env.prod -f docker-compose.prod.yml -p "$GEOFLOW_COMPOSE_PROJECT" "$@"; }
   dc exec app php artisan down
   dc stop $(dc config --services | grep -vxE 'postgres|redis|init|app')
   dc stop app
   ```

2. 把旧目录的完整 `storage/` 复制到**新部署目录**，保留文件权限。然后在新目录定义同样的 `GEOFLOW_COMPOSE_PROJECT` 和 `dc`，构建镜像并预检。如果 `.env.prod` 中设置了 `GEOFLOW_APP_IMAGE` 或 `GEOFLOW_WEB_IMAGE`，改为新版本的镜像名。官方 3.2.1 的来源序列为 `4`。核对报告中的待执行迁移数量，记下 `plan_sha256`。

   ```bash
   dc config --quiet
   dc build app web
   dc run --rm --no-deps \
     -e AUTO_MIGRATE=false -e AUTO_INSTALL_ONCE=false -e AUTO_OPTIMIZE=false \
     app php artisan geoflow:upgrade --phase=inspect --source-sequence=4 --json
   ```

3. 确认已排空并完成备份后，执行迁移和数据回填，再验证结果。

   ```bash
   GEOFLOW_OPERATION=upgrade-331-maintenance-001
   GEOFLOW_PLAN_SHA256=PLAN_SHA256_FROM_INSPECT
   dc run --rm --no-deps \
     -e AUTO_MIGRATE=false -e AUTO_INSTALL_ONCE=false -e AUTO_OPTIMIZE=false \
     -e GEOFLOW_SECURITY_FRESH_INSTALL_CONFIRMED=false \
     -e GEOFLOW_SECURITY_UPGRADE_DRAIN_CONFIRMED=true \
     app php artisan geoflow:upgrade --phase=apply --strategy=maintenance \
     --source-sequence=4 --operation="$GEOFLOW_OPERATION" \
     --plan-sha256="$GEOFLOW_PLAN_SHA256" --json
   dc run --rm --no-deps \
     -e AUTO_MIGRATE=false -e AUTO_INSTALL_ONCE=false -e AUTO_OPTIMIZE=false \
     app php artisan geoflow:upgrade --phase=verify --strategy=maintenance \
     --source-sequence=4 --operation="$GEOFLOW_OPERATION" \
     --plan-sha256="$GEOFLOW_PLAN_SHA256" --json
   ```

   执行停在 `security_audit` 时，运行 `dc run --rm --no-deps -e AUTO_OPTIMIZE=false app php artisan geoflow:security-audit` 查看原因。配置了 `GEOFLOW_OUTBOUND_PRIVATE_TARGETS`（例如连接内网模型）的站点一定会停在这里：逐项确认例外仍有必要，在停机状态下先清空该项，用同一操作编号重新执行上面两条命令，通过后再恢复原值。停在 `retrieval_backfill` 时，按[生产部署 3.1 节](DEPLOYMENT.md#31-受管图片删除升级门禁)处理 `tasks_deferred`。

4. 两条命令都返回 `"status":"pass"` 后，启动新版本。`generation-queue` 是新增服务，不启动也能运行，但同一时刻只生成一篇文章。

   ```bash
   dc up -d --wait ai-quality-deadlines-queue
   dc up -d --remove-orphans app web queue ai-quality-queue ai-quality-backfill-queue \
     ai-quality-deadlines-queue ai-optimization-queue knowledge-queue scheduler reverb generation-queue
   dc exec app php artisan up
   ```

## 升级后检查

1. 核对 `/up`、首页、管理员登录、文章、上传、知识库和任务列表。启动一个任务，确认文章能够生成。
2. 运行部署配置检查，逐项处理结果：`dc run --rm app php artisan geoflow:security-audit --config`
3. **重新下载并覆盖每个目标站点的程序包。** 服务端升级不会更新已部署在目标站点上的程序，旧程序包仍缺少本版本的安全修复。
4. 检查员工账号以前创建的城市同步任务，确认内容和目标城市符合预期。
5. 旧规则判定为禁止发布的文章不会自动改判，需要重新质检。只有超级管理员可以直接放行。
6. 为 AI 质检选择与写作不同的模型，可以减少同一模型重复同样的错误。

## 更换示例口令

在维护窗口内、应用停止后执行。先修改数据库，再修改 `.env.prod` 中的 `DB_PASSWORD`，两处必须一致。

```bash
dc exec postgres sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
```

在打开的会话中输入 `\password`，按提示设置新口令，不会留在命令历史中。修改 `REVERB_APP_SECRET` 后重新创建 `app`、`reverb` 和全部队列服务。

## 回滚

- 失败时保留维护状态和日志，用旧代码、旧镜像、原 `APP_KEY` 和同一时间点的数据库、Redis、存储与配置恢复，验收后再切回。
- 新版本已接收写入时，先备份新增数据，再制定对账方案。
- 目标版本没有 `generation-queue` 时，按[生产部署第 7 节](DEPLOYMENT.md#7-回滚与更新)先处理留在该队列中的任务。
