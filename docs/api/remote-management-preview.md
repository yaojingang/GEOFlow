# GEOFlow 远程管理预览版覆盖说明

当前预览包含两个入口。账号入口使用 Core 契约 `account-g-1`、CLI `0.4.0-preview.3` 和 Skill `1.2.0-preview.3`。原管理协议 1.0 继续服务旧命令。

## 五类账号管理

部署方先按[灰度与恢复指南](account-rollout.md)配置试点名单与业务域。本人登录时选择 account 授权包。使用 `geoflow account catalog --profile ops` 查看可用动作，使用 `geoflow account describe projects.get --profile ops` 查单项要求。账号目录按实例开关、角色、授权包和发布策略生成，服务端仍逐次检查项目、站点和对象。预演成功后核对计划与请求号，执行后查询回执并回读目标。

[账号操作说明](../../.agents/skills/geoflow/references/account-task.md)覆盖项目与成员、任务、表单与线索、文章与专题、素材、知识与 AI、分发与托管站、站点与主题、统计、治理与系统升级。旧 scope 令牌不能直接进入账号通道。

## 原管理协议已实现的入口

- 无 Core 依赖的独立 PHAR 构建、本地签名包校验安装、升级中断恢复；官方分发与正式密钥尚未发布。
- 显式 scope 登录、多 profile、身份/能力查询、当前令牌撤销。
- 旧文章、任务、素材、目录与作业命令继续保留。
- 任务入队的实例/账号/客户端请求 ID 收据、响应丢失后查询及重新登录续接。
- 主站只读配置；内置及安装主题发现、草稿、不可变文件版本、分块读取、原子文件修改、代码授权、真实内容预览、丢弃与受保护清理。
- 后台外观写入共用配置锁与快照摘要，冲突返回 409。

`api tasks.enqueue` 使用 `--client-request-id` 续接；旧 `task enqueue` 继续使用 `--idempotency-key`。收据操作拒绝后者，服务端也拒绝同时提供两种请求头，避免去重保护被静默忽略。

草稿创建和修改当前没有新管理收据，不能自动重发。`idempotent` 声明只用于已实现相应保护的操作。普通文件上限 5 MiB；通过 MIME、结构及 `ffprobe` 校验的视频上限 25 MiB。单次文本读取 256 KiB、JSON 修改批次 1 MiB；其他大文件传输仍待后续实现。原生 Blade 必须由获得显式代码权限和短期草稿授权的可信超级管理员执行。

## 原协议的专题相关能力

专题内容的创建、编辑、审核、发布及批量操作通过登录后的内容管理执行。现有任务 API/CLI 可使用 `content_type=topic` 创建和管理专题任务，仍需满足实例权限、模型访问、标题资产和来源规则；授权账号可通过账号操作目录管理专题内容。

主题契约及草稿预览支持专题列表、专题详情和专题空态。预览继续使用签名、修订版本和代码授权约束，不会切换正式模板。专题模板设计、复刻及修改流程见 [Skill 专题工作流](../../.agents/skills/geoflow/references/topic-workflow.md)。

## 原协议的主题发布限制

原管理协议的 capabilities.theme_publication.available 仍为 false。账号入口按后台已有操作提供主题包、复刻和站点设置能力。生产环境的多副本切换、一致备份、正式签名和完整灾备仍需独立验收。

## 覆盖台账与契约

- [覆盖清单](management-coverage.json)收录 457 条后台路由、41 项旧 CLI 操作、24 项原管理操作与 13 个账号端点。451 条直接映射，1 条按目标执行，5 条已退役。511 个操作标识含会话控制和目录适配。
- [OpenAPI](management-openapi.json)列出会话、任务、通用动作与回执入口。嵌套业务输入仍以实时目录与服务端校验为准。
- [G 批验收证据](../reports/2026-12-21-cli-parity/account-batch-g.json)按账号记录允许、拒绝及回读场景。路由映射不代表所有环境都已验证。
- 更新台账时运行 `ADMIN_BASE_PATH=geo_admin php scripts/export-management-coverage.php`。CI 增加参数 `--check` 校验漂移。脚本同时生成[Skill 操作索引](../../.agents/skills/geoflow/references/account-index.json)。

## 数据升级与验收

升级前核对 [迁移计划](../../deployment/upgrade-plan.json)，按部署要求执行维护、备份和恢复检查。旧入口的使用方法见 [CLI 工作流](../../.agents/skills/geoflow/references/remote-cli-workflow.md)。隔离测试、外部沙箱和正式环境验收分开记录。
