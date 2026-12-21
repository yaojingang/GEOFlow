# GEOFlow 账号管理灰度、发行与恢复

适用版本为 Core 契约 `account-g-1`、CLI `0.4.0-preview.3` 与 Skill `1.2.0-preview.3`。预览只用于验收。生产发布仍须固定源码提交并按[发行流程](../../packages/geoflow-cli/DISTRIBUTION.md)独立核验签名、信任根与发行序号。

## 账号与范围

五类账号使用同一登录方式。超级管理员、全项目管理员、指定项目管理员、员工和客户各自保留后台权限。项目归属、归档、可导出标志、托管站、个人资源及具体对象仍逐次检查。账号权限、会话授权包与服务端灰度范围取交集。只有选用 account 授权包且相关域完全开放时，才按该账号的后台权限验收。read 和 tasks 是主动缩权。

1. 在隔离实例先核对实例标识、恢复代次和部署版本。可从受信任实例已有管理会话的 instance_id 或部署端的 management_instance_id 读取。默认试点名单为空。
2. 由部署方配置允许的数字 ID 及发布策略。以下示例只允许 12 号账号访问项目只读功能，其他域全部关闭。替换示例实例 ID，保持 JSON 单行。客户端环境变量不能扩大权限。

```dotenv
GEOFLOW_ACCOUNT_PILOT_ADMIN_IDS=12
GEOFLOW_ACCOUNT_ROLLOUT='{"instance_id":"REPLACE_WITH_INSTANCE_ID","revision":1,"accounts":{"12":{"projects":"read"}}}'
```

3. 刷新服务端配置缓存，重启常驻服务和队列，逐个实例确认生效。每次调整都使用新的正整数 revision，包括回退。服务端将整份配置摘要绑定到会话，变更后所有试点用户重新登录。禁止复用旧策略原文，以免未过期会话重新可用。紧急全停时清空名单，并使用新 revision 和空 accounts 对象。**留空策略会沿用旧试点名单的全域权限**，仅删除策略无法停用试点。
4. 依次验证隔离环境、账号只读、单域可逆写入、受保护操作、全量开放。每轮保留一个业务周期和一次异常演练的证据。read 只显示安全读取子集，导出、下载和密钥受独立限制。write 仍需权限、预演、用户授权和回读。off、未列出域或未知账号拒绝访问。登录、身份核对与退出属于会话控制。
5. 业务域为 personal、projects、tasks、articles、topics、materials、knowledge、ai、distribution、cities、publication、links、site、leads、analytics、urls、governance、updates。按[操作索引](../../.agents/skills/geoflow/references/account-index.json)逐项查所属域。专题任务归 tasks，专题内容归 topics。任务批量入口按目标执行，start 对应审核后 enqueue。切换状态的 start 只激活任务。两处 stop 都停止任务。逐项核对成功、失败和冲突。

## 用户操作

```sh
geoflow account info
geoflow login --profile ops --base-url "$INSTANCE_URL" --username "$ADMIN_USER" --permission-set account
geoflow account whoami --profile ops
geoflow account catalog --profile ops
geoflow account describe projects.get --profile ops
geoflow account project list --profile ops
python3 "$SKILL/scripts/account_task.py" catalog --profile ops --cli "$ABSOLUTE_CLI" --cli-sha256 "$TRUSTED_SHA256"
geoflow account receipt "$REQUEST_ID" --profile ops
geoflow account logout --profile ops
```

登录在本人终端交互完成。核对实例、角色、范围和目录摘要。目录缺项、目标不可见或版本不匹配时停止。不得改用其他令牌或扩大权限。写入依照[账号操作说明](../../.agents/skills/geoflow/references/account-task.md)预演并保留请求号。排队和外送状态分开核实。报告只保存脱敏结果。

## 兼容、告警与回退

| Core / CLI / Skill | 账号入口 |
|---|---|
| F / F / F | 旧版契约内操作 |
| G / G / G | 当前账号目录内操作 |
| 其余六种组合 | 停止不兼容操作，成套切换并重新登录 |

按实例、域和请求号监视拒绝率、回读差异、未结回执、队列积压、重复计费或外送、契约不符。出现任一越权、敏感泄露、漏写、错误成功或重复不可逆操作，立即冻结相关写入，泄露时关闭整个域，停止新任务认领。保留审计，核实在途队列与外部系统。配置变化不能撤回已经执行的外送。

回退前记录请求号和部署版本，退出会话并撤销受影响令牌。旧 Core 不识别新灰度策略，切回前先清空试点名单。只恢复仍受信任的配套版本，保留数据表和回执，禁止删表或重放未知结果。恢复授权后由同一账号核对回执和业务对象。停用或只读期间无法查询的写回执交管理员对账。宿主恢复按独立恢复计划执行。

## 复验与放行

在独立源码副本安装 Composer 依赖并构建前端，准备 PHP 8.3+、Python 3.12+、requests、beautifulsoup4、psycopg 3 和本地 pgvector/pgvector:pg18 镜像。目录参数指向不存在的临时目录。测试候选使用一天有效的临时信任根，禁止用于正式部署。

```sh
ADMIN_BASE_PATH=geo_admin php scripts/export-management-coverage.php --check
python3 -B tests/Browser/account_candidate.py "$TMPDIR/candidate"
export GEOFLOW_TEST_CANDIDATE="$TMPDIR/candidate"
python3 -B tests/Browser/account_batch_g.py
python3 -B tests/Browser/account_batch_g.py --postgres
python3 -B tests/Browser/account_acceptance.py "$GEOFLOW_TEST_CANDIDATE" --run "$TMPDIR/evidence"
python3 -B tests/Browser/account_acceptance.py "$GEOFLOW_TEST_CANDIDATE" --check-results "$TMPDIR/evidence"
python3 -B tests/Browser/account_load.py --postgres
```

版本演练另备 F 批独立源码副本，在旧副本内用新版本的 account_candidate.py 和单独密钥 ID 构建 F 包，再从当前副本运行 `python3 -B tests/Browser/account_versions.py "$F_ROOT" "$F_CANDIDATE" "$GEOFLOW_TEST_CANDIDATE"`。手工触发 CI 可复验全矩阵。失败时检查首个失败的场景、账号、入口和对象范围，用新快照复现。保留失败证据，禁止跳过断言或混入其他发行包的结果。

覆盖表记录路由与操作的关联，验收记录由各场景的实际断言产生。缺少目标环境、外部沙箱、独立平台或负载证据时保持预览状态。

## G 批上线前复验

[本轮验收记录](../reports/2026-12-21-cli-parity/account-batch-g-preflight.md)列出了已验证的范围。下面的命令在独立源码副本中运行。使用 Python 3.12 以上版本，准备上节的全部依赖、Docker、本机 GitHub CLI 和仓库外的临时目录。使用本地 Docker 引擎，确保它能挂载源码、模型文件和系统临时目录。WSL 在发行版自己的 Linux 文件系统中运行，使用普通用户。使用无环境文件、无配置缓存的独立副本。

### 准备隔离环境

从 Qwen 官方仓库的固定提交下载模型，使用临时目录保存。脚本验证模型摘要后才启动推理进程。准备阶段需要网络，推理和接收文章的容器仅连接测试内网。账号、凭据和内容均由测试创建。模型使用 CPU，磁盘需容纳生产镜像和历史记录数据。

```bash
set -eu
QA_DIR="$(mktemp -d)"
export QA_DIR
export MODEL="$QA_DIR/qwen.gguf"
export IMAGE="geoflow-qa:$(git rev-parse --short HEAD)"
docker pull pgvector/pgvector:pg18
docker pull redis:8-alpine
docker pull nginx:1.27-alpine
docker pull wordpress@sha256:30bff39330d1693b0ce13d32fc9b7bb67193064f040b7d60d3494e136fa599d4
docker pull mysql@sha256:b3b90af2a6552ae30c266fdb7d5dd55f3afb72404bb78d37fe8a23eb857fd3fb
docker pull ghcr.io/ggml-org/llama.cpp@sha256:2819eb6e66a3748779389ee00ad9fa3b70671db6f066fa259931b732b5e72c10
curl -fL --proto '=https' --retry 2 -o "$MODEL" \
  https://huggingface.co/Qwen/Qwen2.5-0.5B-Instruct-GGUF/resolve/9217f5db79a29953eb74d5343926648285ec7e67/qwen2.5-0.5b-instruct-q4_k_m.gguf
docker build -f docker/Dockerfile.prod --build-arg PHP_FPM_IMAGE=php:8.4.25-fpm-bookworm -t "$IMAGE" .
python3 -B tests/Browser/test_account_preflight.py
```

### 多副本和持续负载

在隔离网络启动 WordPress 和 MySQL，使用一次性应用密码。每次发布后从 WordPress 回读标题、正文、状态和别名，同时核对 Agent 文件、数据库和任务回执。每次重建快照前仅清空本次运行创建的接收端。正式签名复验要求每个账号持续运行至少 300 秒，逐轮检查两项目访问结果、三种客户端的项目列表、个人设置写入和回执。单机多容器的结果只覆盖应用级故障切换。

独立 Windows 运行器的 cli-wsl 工作流在 WSL 内用普通用户安装预览包，复验五类账号的四个入口。手动运行该工作流时指定主分支签名任务、归档摘要、公钥版本和提交，先在 Ubuntu 校验来源和签名，再把相同字节交给 WSL。完整平台验收仍需使用下节命令。

另由 account_cluster.py 启动两个生产入口、共享存储、数据库会话、Redis、两个常驻队列进程和生产 Nginx 模板。仅把访问日志改为记录上游、方法和状态，使用本机回环端口及隔离数据。该阶段不挂载测试路由。

### 预览复验

预览包沿用上节生成的临时候选。多副本测试逐个核对五类账号的项目范围、导出、模型连接、分发通道、队列发布和接收端结果。压测单独创建 PostgreSQL，固定绑定回环地址的 55439 端口。若端口已占用，保留现有服务，在其他隔离机器运行。压测检查两个分类规模、三个文章规模、最长历史记录和托管站刷新，少一档就会失败。

```bash
export GEOFLOW_PARITY_CLIENT=skill
python3 -B tests/Browser/account_cluster.py --image "$IMAGE" --seconds 300 > "$QA_DIR/cluster.jsonl"
python3 -B tests/Browser/account_replicas.py --image "$IMAGE" --model "$MODEL" --mixed-seconds 300 > "$QA_DIR/replicas.jsonl"
python3 -B tests/Browser/account_scale.py > "$QA_DIR/scale.json"
```

### 正式签名包与 WSL

按 [CLI 发行流程](../../packages/geoflow-cli/DISTRIBUTION.md)取得经过审批的候选及签名产物。`SIGNED_DIR` 指向签名工作流下载目录，其中包括 release.json 和签名归档。归档摘要、信任根版本、信任根提交均取自批准的发行记录。检出对应提交的干净副本，重新构建同版应用镜像。分别在 WSL、原生 Linux 和 macOS 执行，目标参数依次使用 `wsl`、`linux` 和 `darwin`。

```bash
python3 -B tests/Browser/account_signed.py --target wsl \
  --signed "$SIGNED_DIR" --sha256 "$ARCHIVE_SHA256" \
  --trust-version "$TRUST_VERSION" --trust-commit "$TRUST_COMMIT" \
  --image "$IMAGE" --model "$MODEL" --output "$QA_DIR/signed-wsl"
```

脚本核对签名工作流证明、原始候选有效期、标签与独立信任根、归档摘要、来源提交和 PHAR 签名。随后安装该归档中的 CLI，执行 31 组对照、多副本测试、项目列表采样和大规模压测。仅当全程成功才写入 `signed-acceptance.json`。失败时保留本轮结果，下一次使用新目录。验收脚本不会创建签名密钥、发布 Release 或部署生产。目标集群、真实供应商和灰度周期仍须分别记录。
