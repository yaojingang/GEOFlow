# GEOFlow CLI 能否接管后台管理？

> 历史基线，记录实施前的检查或设计。后续进展见 [G 批验收记录](account-batch-g.md) 和 [当前操作清单](../../api/management-coverage.json)。

2026-12-21 ｜ Core 3.3.0 ｜ `d5b1bccd1090d5677bdb5bb46e4de0b97f983695` ｜ 隔离实例复核

目前只能接管部分工作。全项目管理员可以管理常用内容，超级管理员即使拿到全部 18 项可申请权限，也无法用 CLI 管理项目成员、配置分发渠道或正式发布主题

**建议先打通任务管理流程**，让同一个账号选择项目、编辑任务、核对渠道和城市策略、提交执行并查回结果。先让这条流程与 Web 结果相同，再按业务域扩展

检查对象为当前仓库、本机安装版和临时 Laravel 实例。未指定线上目标，未连接任何生产或客户实例。以下权限结论适用于该版本与测试配置

## 1 同一账号在两端能做什么

用 5 个临时账号分别登录 Web 和 CLI，逐一请求项目、文章、任务、管理员列表。四种角色中，普通管理员按项目范围拆成两种情景

### 五类账号的实际访问结果

四个页面的结果为 HTTP 状态码。200 表示能打开页面，空项目也可返回 200。权限键来自角色矩阵，资源归属和字段限制另算

| 账号 | 项目 | 文章 | 任务 | 管理员 | 角色权限键 | 常规 CLI 登录 |
|---|---|---|---|---|---|---|
| 超级管理员 | 200 | 200 | 200 | 200 | 31 | 允许，可申请 18 项 |
| 全项目管理员 | 200 | 200 | 200 | 403 | 24 | 允许，可申请 10 项 |
| 指定项目管理员 | 200 | 200 | 200 | 403 | 24 | 拒绝 |
| 员工 | 200 | 200 | 200 | 403 | 15 | 拒绝 |
| 客户 | 200 | 200 | 403 | 403 | 5 | 拒绝 |

[AdminAuthorizationService.php:16](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Admin/AdminAuthorizationService.php#L16) · [Admin.php:125](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Models/Admin.php#L125) · [ApiAdminAuthService.php:58](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ApiAdminAuthService.php#L58) · [AuthenticateApiToken.php:46](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Middleware/AuthenticateApiToken.php#L46) · [AdminProjectScopingTest.php:105](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/tests/Feature/AdminProjectScopingTest.php#L105)

项目限定账号、员工和客户即使只申请 `articles:read` 也被拒绝。员工另有浏览器设备协议。要让指定项目管理员使用 CLI，必须先把项目筛选、资源校验和导出权限接到 API，再开放登录

[ProjectContextResolver.php:110](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Admin/ProjectContextResolver.php#L110) · [ProjectContextResolver.php:225](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Admin/ProjectContextResolver.php#L225) · [ProjectScopedQueryService.php:39](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Admin/ProjectScopedQueryService.php#L39)

### 拿到授权后，命令仍受资源和实例状态约束

管理操作数来自 capabilities 返回的 operations 数组。隔离环境未连接 Updater 宿主机，管理操作数不含常规内容命令

| 实测配置 | 已授予 | 管理操作 | 观察到的结果 |
|---|---|---|---|
| 超管申请全部 | 18 | 18 | 主题列表可读，远程发布关闭，Updater 不可用 |
| 全项目管理员申请可用权限 | 10 | 8 | 文章与主站可查，主题列表被拒 |
| 普通管理员省略权限参数 | 9 | 6 | 文章可查，主站列表被拒，默认权限含写入和发布 |
| 普通管理员只读文章 | 1 | 5 | `article list` 成功，`api article.list` 失败 |
| 超管仅申请任务写入 | 1 | 6 | 显示可入队，自动发布任务执行时要求 `articles:publish` |

[ApiTokenService.php:235](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ApiTokenService.php#L235) · [ApiTokenService.php:146](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ApiTokenService.php#L146) · [ManagementScopePolicy.php:13](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ManagementScopePolicy.php#L13) · [ManagementSessionController.php:21](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Controllers/Api/V1/ManagementSessionController.php#L21) · [TaskController.php:242](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Controllers/Api/V1/TaskController.php#L242) · [Task.php:292](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Models/Task.php#L292)

默认九项包含目录、任务、作业、文章和素材。普通管理员可另申请 `sites:read`，超管再加三项主题权限和五项运维权限。旧令牌的 `*` 不覆盖新增管理权限。显式请求的权限集合按整组校验

[ApiManagementConnectionTest.php:32](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/tests/Feature/ApiManagementConnectionTest.php#L32) · [ThemeManagementPolicy.php:10](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ThemeManagementPolicy.php#L10)

## 2 一条成功的命令漏掉了城市分站设置

临时任务原本暂停且只在本地发布。用已授予 18 项权限的超级管理员修改名称、发布范围和城市策略，再通过 CLI 与 Laravel 模型分别回读

### 任务更新逐字段核对

仓库版 task update 退出码为 0。两次独立运行都观察到名称和范围生效，城市策略记录仍不存在

| 输入字段 | 提交值 | 回读 | 判断 |
|---|---|---|---|
| `name` | 新测试名称 | 一致 | 生效 |
| `publish_scope` | `local_and_distribution` | 一致 | 生效 |
| `city_subsite_enabled` | `true` | CLI 无此字段，模型关系查询为假 | 未生效 |

[TaskController.php:554](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Controllers/Admin/TaskController.php#L554) · [UpdateTaskRequest.php:20](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Requests/Api/UpdateTaskRequest.php#L20) · [TaskController.php:89](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Controllers/Api/V1/TaskController.php#L89) · [TaskController.php:403](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Controllers/Admin/TaskController.php#L403)

**Web 和 API 保存的字段不同**。Web 会锁定渠道选择、复核任务版本，并在事务里同步渠道和城市策略。API 只传递请求校验通过的字段，字段表没有城市开关和具体渠道 ID。创建任务时的项目归属也要补齐。这个结果只证明测试任务的保存差异，未触发真实分发

**建议优先防止部分保存**，让新版管理接口遇到不支持的字段时拒绝整次写入，返回 422 并列出字段。旧接口先发布兼容提示。随后共用任务保存服务，返回实际生效的项目、渠道、城市策略和版本，Skill 对照输入回读后再报成功

### Skill 会在哪些步骤误导操作者

前两项是实际调用结果，后两项由运行帮助、参考文档与源码交叉核对

| 场景 | 证据 | 建议 |
|---|---|---|
| 复制登录示例 | 普通管理员申请主题权限后整组被拒。示例只含站点和主题，超管照抄也缺内容权限 | 按只读、内容运营、主题代码和运维拆示例，明确每组权限 |
| 诊断拒绝 | 指定项目管理员登录被拒，CLI 仍提示令牌缺少权限。这时还没发令牌 | 区分角色、项目、令牌、资源状态和二次验证，保留服务端原因 |
| 探测命令 | 旧版执行 `article schedule --help` 和 `updater status --help` 均返回全局帮助且退出成功 | 提供机器可读的客户端动作清单，按版本和实例求交集 |
| 生成任务参数 | 参考图仍列 0.2.0，把 `need_review` 列为可选，漏掉 `draft_only`。非专题任务创建要求显式审核设置 | 按命令版本生成示例和输入规则，区分普通任务与专题任务 |

[remote-cli-workflow.md:12](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/.agents/skills/geoflow/references/remote-cli-workflow.md#L12) · [Entrypoint.php:51](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Console/GeoFlowCli/Entrypoint.php#L51) · [CommandDispatcher.php:68](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Console/GeoFlowCli/CommandDispatcher.php#L68) · [geoflow-current-capability-map.md:26](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/.agents/skills/geoflow/references/geoflow-current-capability-map.md#L26) · [TaskJobHandler.php:48](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Console/GeoFlowCli/TaskJobHandler.php#L48)

## 3 命令、接口与后台业务的缺口

Skill 负责指导操作，实际客户端来自 PATH 或仓库入口。只统计 CLI 可直接完成的工作，浏览器表单、直接请求 API、服务器脚本和内部 AI 工具分别记录

### 本机与仓库存在两处版本偏差

同一份授权在旧版上仍能查询身份、能力、文章、主站与主题列表。新命令需要实际升级客户端

| 组件 | 本机 | 仓库 | 影响 |
|---|---|---|---|
| CLI | 0.3.0-preview.1 · 52 条用法 | 0.4.0-preview.2 · 64 条用法 | 少 10 条 Updater 用法和文章排期、暂存。审核与发布还缺工作流版本参数，发布缺风险说明 |
| Skill | 1.2.0-preview.2 | 1.2.0-preview.2 | 排除缓存仍有 7 个文件不同，含入口、专题流程、代理配置与评测。相同版本号无法证明包内容相同 |

[SKILL.md:10](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/.agents/skills/geoflow/SKILL.md#L10) · [operation-boundary.md:15](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/.agents/skills/geoflow/references/operation-boundary.md#L15) · [CommandSpec.php:43](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Console/GeoFlowCli/CommandSpec.php#L43) · [version.json:2](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/version.json#L2)

当前 Skill 允许在授权下回退到 API、Web 或本地维护命令。建议加入“仅用 CLI”模式，选定可执行文件后锁定其路径和版本。缺少能力时明确指出受限的环节，禁止自动改用后台会话、调用服务器命令或更换账号

### 74 个 API 签名中，哪些适合继续接入

按 HTTP 方法与路径去重，忽略 HEAD。39 个旧操作加 24 个管理操作，共用三处路径后得到 60 个签名

| 类别 | 签名数 | 处理方式 |
|---|---|---|
| CLI 已注册 | 60 | 质检与优化状态共用查询，素材条目创建和上传共用写入，任务入队有两种协议 |
| 浏览器协议 | 10 | 设备授权、会话、人工发布的认领和回执保留独立协议。后台管理需要单独的管理接口 |
| 签名预览 | 2 | 用短期链接访问预览与资源，保留签名边界 |
| 已有 API 待接 CLI | 2 | 按运行记录读取优化候选、回滚该次优化。当前只读最新候选，测试明确排除这两项 |

[OperationRegistry.php:13](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Console/GeoFlowCli/OperationRegistry.php#L13) · [ManagementOperationRegistry.php:13](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Support/Api/ManagementOperationRegistry.php#L13) · [api.php:195](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/routes/api.php#L195) · [OperationRegistryTest.php:26](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/tests/Unit/GeoFlowCli/OperationRegistryTest.php#L26) · [api.php:78](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/routes/api.php#L78)

通用 `geoflow api` 只识别本地管理注册表中的操作 ID。24 项里 6 项 Updater 必须使用专用命令，其余最多 18 项走通用入口或内部转发。旧命令独立分派。正常情况下 `doctor` 读取能力并比对身份，旧服务通过目录探测也可能返回 0，需同时读 `management_supported`

[ManagementHandler.php:137](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Console/GeoFlowCli/ManagementHandler.php#L137) · [ManagementHandler.php:27](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Console/GeoFlowCli/ManagementHandler.php#L27)

### 11 月方案之后新增的 35 条后台路由

旧案 422 条路由的名称、方法、默认路径和处理器仍能对应。当前 457 条含 182 条 GET 和 275 条其他方法，其中 166 条挂有超管中间件

| 新增领域 | 数量 | 原方案需追加 |
|---|---|---|
| 项目与成员 | 11 | 可见项目、成员分配、客户账号与状态切换 |
| 城市分站分发 | 10 | 绑定、批量、上线与配置 |
| 分站内容 | 8 | 文章覆盖、专题复制和城市简介 |
| AI 工作台 | 5 | 附件、对话干预、交互确认和受保护动作 |
| 城市地区 | 1 | 地区目录 |

[web.php:244](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/routes/web.php#L244) · [management-coverage.json:4](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/docs/api/management-coverage.json#L4) · [remote-management-preview.md:31](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/docs/api/remote-management-preview.md#L31) · [export-management-coverage.php:15](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/scripts/export-management-coverage.php#L15)

说明文档仍写 388 条。导出器给全部 457 条写入 `pending_domain_mapping`，CI 只比较导出文件是否变化。下表和检索页采用本次人工静态对照，84 条找到相近入口，362 条未识别直接对应，余下为 2 条仅 API、2 条设备连接、5 条停用入口、2 条导航或界面偏好。一个列表、一个批量操作和一张表单的价值不同，不能据此计算业务等权率

### 按业务结果划分的 18 个领域

括号内为 Web 路由数。相近命令可能仅能读取部分字段、处理单条记录或返回下拉选项。以下判断基于静态契约及已列明的实测

| 领域 | CLI 当前可用范围 | 要达到同账号管理还缺什么 |
|---|---|---|
| 身份与个人设置（12） | 登录、绑定、查询身份、退出当前令牌 | 资料、改密、设备管理与权限调整 |
| 项目与成员（11） | 无专用入口 | 选择项目、管理项目与成员、导出授权 |
| 任务（13） | 常规增改查删、启停、入队、作业、专题任务 | 项目、渠道绑定、城市策略、批量、恢复、健康与工作进程 |
| 文章（29） | 单篇审核、发布、排期、暂存、移入回收站、质检与优化 | 按次候选和回滚、批量语义、导出、还原、永久删除、编辑辅助 |
| 专题（27） | 可创建专题任务和预览模板 | 专题正文、版本、审核发布、路径和批次管理 |
| 素材与分类（56） | 作者、分类、关键词、标题、图片及基础条目操作 | 批量导入、标题 AI 生成、图片标签和页面级字段 |
| 知识治理（45） | 基础库增改查删、分块读取 | 事实、证据、版本、企业知识发布、系统知识限制 |
| AI 配置与工作台（49） | 目录返回可选模型和内容提示词 | 所有权与共享、配置测试、对话、附件及敏感操作 |
| 分发与托管站（54） | 任务可选分发策略 | 渠道、托管站、Agent 同步、凭据、投递重试和安全删除 |
| 分站内容与地区（9） | 无专用入口 | 分站文章、城市简介、专题复制、地区列表 |
| 人工发布（15） | 设备协议独立 | 发布单、状态流转、账号与人设，保留人工确认 |
| 链接池（25） | 无专用入口 | 导入预检、活动发布暂停、应急与主题适配 |
| 站点设置与主题（43） | 主站白名单字段、主题草稿、签名预览 | 配置写入、主题包、复制、正式发布、字段回滚 |
| 线索与表单（11） | 无专用入口 | 表单、线索跟进、项目级导出与脱敏 |
| 看板与统计（14） | 无专用入口 | 流量、内容、线索、分发与 AI 可见性 |
| 网址导入与变更（14） | 无专用入口 | 导入、预览、确认、取消和迁移表下载 |
| 系统治理（15） | 可撤销自己的当前令牌 | 用户、令牌全生命周期、审计和安全设置 |
| 系统升级（15） | 新版有计划、备份、更新、恢复、切回与收据 | 依赖合格宿主机。首次引导、历史与灾备需分开验收 |

[remote-management-preview.md:19](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/docs/api/remote-management-preview.md#L19) · [CatalogGeoFlowService.php:23](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/GeoFlow/CatalogGeoFlowService.php#L23) · [MaterialLibraryService.php:37](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/GeoFlow/MaterialLibraryService.php#L37) · [ManagementSiteQuery.php:10](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ManagementSiteQuery.php#L10) · [ThemeReleaseService.php:15](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ThemeReleaseService.php#L15) · [ManagementUpdaterController.php:23](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Controllers/Api/V1/ManagementUpdaterController.php#L23)

## 4 服务端应让三个入口共用同一套业务规则

建议保留 Laravel、Sanctum、现有 CLI 和管理协议，先从任务保存、项目列表和文章优化提取共享服务。直接把网页表单逐个命令化会复制会话和页面逻辑

### 可以沿用的组件与需要补齐的接口

目标调用顺序为入口认证、解析账号与项目、检查业务动作、执行并回读。Web、CLI 和 AI 保留独立认证，服务端作最终决定

| 位置 | 已有基础 | 新增职责 |
|---|---|---|
| 入口 | Web 会话与 CSRF、公开 API 令牌、内部 Harness 身份 | 统一传入账号、项目、来源、凭据限制和恢复代次。保留内部协议隔离 |
| 动作目录 | 旧操作表、管理注册表、AI 工作台能力定义 | 每个业务动作有稳定 ID，关联 Web 路由、CLI 命令、处理器、输入输出、风险与测试 |
| 权限判定 | 角色矩阵、项目解析器、资源和 AI 所有权检查 | 同一策略决定能否执行、可见对象和返回字段。令牌只能缩小范围 |
| 业务执行 | 任务生命周期、内容服务、分发锁和协同升级 | 共享校验、事务、版本冲突与副作用。每个渠道只转换输入输出 |
| 结果与追踪 | 请求 ID、Web 活动日志、入队收据、宿主机收据 | 记录操作者、项目、目标、授权决定、前后版本、作业与结果。所有敏感值脱敏 |

[AdminAuthorizationService.php:16](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Admin/AdminAuthorizationService.php#L16) · [ProjectContextResolver.php:110](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Admin/ProjectContextResolver.php#L110) · [HarnessActorResolver.php:28](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/AiWorkspace/Harness/HarnessActorResolver.php#L28) · [AdminCapabilityGateway.php:46](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/AiWorkspace/Harness/AdminCapabilityGateway.php#L46) · [internal-ai-harness.php:6](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/routes/internal-ai-harness.php#L6) · [web.php:161](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/routes/web.php#L161) · [AssignApiRequestId.php:13](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Middleware/AssignApiRequestId.php#L13)

**最值得复用的是 3.3.0 的 AI 管家**。内部网关已接收管理员和项目范围，分派项目、分站、线索、模型和治理动作。另一个 AI 能力表有 19 项定义，其中 5 项标为可执行。先抽取查询和写入服务，逐项验证返回字段、范围和分页。内部项目列表有 100 条上限，直接照搬会漏掉后续项目

[Phase2ContentCapabilities.php:92](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/AiWorkspace/Harness/Phase2ContentCapabilities.php#L92) · [Phase3DistributionSiteCapabilities.php:89](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/AiWorkspace/Harness/Phase3DistributionSiteCapabilities.php#L89) · [Phase4GovernanceOpsCapabilities.php:86](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/AiWorkspace/Harness/Phase4GovernanceOpsCapabilities.php#L86) · [AiCapabilityDefinition.php:42](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Ai/Workspace/AiCapabilityDefinition.php#L42)

公开管理接口应独立核验 API 身份，避免依赖 AI 工作台资格。扩展现有注册表，生成 OpenAPI、帮助和 Skill 参数，保留旧 ID 别名。当前 OpenAPI 只覆盖管理集，嵌套结构不完整，Updater 按动作区分的权限也未随静态文档导出

[ManagementOperationRegistry.php:13](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Support/Api/ManagementOperationRegistry.php#L13) · [export-management-coverage.php:15](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/scripts/export-management-coverage.php#L15)

### 四类写入需要不同的恢复方式

当前保护强度取决于操作。扩展时应显式标识是否可以重试、是否有收据及如何核对最终状态

| 操作 | 当前行为 | 设计约束 |
|---|---|---|
| 任务入队 | 旧式使用幂等键，管理入口使用客户端请求 ID 和本地记录。已入队与执行成功有独立状态 | 两种请求头互斥。收据丢失先核对业务状态和恢复历史，禁止自动换 ID 重发 |
| 主题草稿 | 代码授权 30 分钟，预览签名 15 分钟。草稿创建与修改没有通用收据 | 丢响应先核对版本及文件摘要。正式发布需原子绑定、回滚、回读和升级联锁 |
| 分发渠道删除 | Web 已有准备删除、在途操作检查和锁内影响复核。准备阶段会改变状态 | 新增只读预检，再按原流程确认准备和最终删除。远程操作及导出保留租约 |
| Updater | Web 与 API 共用服务，宿主机独立记录计划和结果。恢复可进入后台挂起状态 | 核对账号、计划摘要、授权码与恢复代次。后台挂起时单独提示待对账，禁止报告全站恢复 |

[ManagementOperationService.php:21](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ManagementOperationService.php#L21) · [ManagementHandler.php:171](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Console/GeoFlowCli/ManagementHandler.php#L171) · [ThemeWorkspaceAuthorization.php:49](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ThemeWorkspaceAuthorization.php#L49) · [ThemeWorkspacePreview.php:59](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ThemeWorkspacePreview.php#L59) · [DistributionChannelDeletionService.php:308](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/GeoFlow/DistributionChannelDeletionService.php#L308) · [CoordinatedUpdaterController.php:45](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Controllers/Admin/CoordinatedUpdaterController.php#L45) · [RemoteUpdaterService.php:83](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/SystemUpdater/RemoteUpdaterService.php#L83) · [RemoteUpdaterService.php:223](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/SystemUpdater/RemoteUpdaterService.php#L223) · [GuardRecoveryTraffic.php:46](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Http/Middleware/GuardRecoveryTraffic.php#L46)

异步动作要区分一次性委托和长期计划。前者在执行前重查账号、项目和授权。后者记录计划所有者，撤销成员时暂停或改派。可复用现有 AI 执行前的账号、角色、配置版本复核，并增加项目成员版本。链接池主题适配有独立发布条件，不能据此开放通用主题发布

[AiExecutionAccessGuard.php:22](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/GeoFlow/AiExecutionAccessGuard.php#L22) · [Admin.php:185](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Models/Admin.php#L185) · [ThemeReleaseService.php:15](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Services/Api/ThemeReleaseService.php#L15)

## 5 五个成熟项目如何处理同类问题

按与 GEOFlow 问题的相关性选取样本。查看官方文档，并核对 WordPress、kubectl、GitHub CLI 和 AWS CLI 的实现。下面的 GEOFlow 命令名均为设计建议

### 哪些机制可以直接借鉴

优先借鉴 WordPress 的业务动作定义和 Kubernetes 的授权预检，其余三项解决日常操作、参数质量与高风险变更

| 项目 | 官方机制 | GEOFlow 的采用方式与边界 |
|---|---|---|
| WordPress Abilities API · [WordPress · Abilities](https://developer.wordpress.org/reference/functions/wp_register_ability/) · [WordPress · REST](https://developer.wordpress.org/apis/abilities-api/rest-api-endpoints/) · [WordPress · WP_Ability](https://raw.githubusercontent.com/WordPress/wordpress-develop/trunk/src/wp-includes/abilities-api/class-wp-ability.php) | 动作声明输入输出、权限与执行回调。公开 REST 需要显式开启 | 给业务动作标注可用渠道。内部 AI 工具默认保持私有，经审核后才向 CLI 开放 |
| Kubernetes / kubectl · [Kubernetes · Authorization](https://kubernetes.io/docs/reference/access-authn-authz/authorization/) · [Kubernetes · Dry run](https://kubernetes.io/docs/reference/using-api/api-concepts/) · [kubectl · cani.go](https://raw.githubusercontent.com/kubernetes/kubectl/master/pkg/cmd/auth/cani.go) | can-i 向服务端提交动作、资源和命名空间。dry-run 单独校验输入和可能结果 | 增加 `auth can-i`，携带项目、目标和关键参数。预检不提交，正式调用再次鉴权 |
| GitHub CLI · [gh api](https://cli.github.com/manual/gh_api) · [gh auth refresh](https://cli.github.com/manual/gh_auth_refresh) · [gh · api.go](https://raw.githubusercontent.com/cli/cli/trunk/pkg/cmd/api/api.go) | gh api 支持自动分页和合并结果，auth refresh 可调整授权范围 | 保留常用语义命令和已注册通用入口，增加可控分页与授权差异提示，禁止自动扩权 |
| AWS CLI · [AWS CLI · Skeleton](https://docs.aws.amazon.com/cli/latest/userguide/cli-usage-skeleton.html) · [AWS · generatecliskeleton.py](https://raw.githubusercontent.com/aws/aws-cli/develop/awscli/customizations/generatecliskeleton.py) | 依据服务模型生成输入样例，支持文件传参和本地参数校验 | 增加 `describe` 与输入样例，校验枚举、条件字段、未知字段及客户端契约版本。敏感字段改走受保护输入 |
| Terraform · [Terraform · plan](https://developer.hashicorp.com/terraform/cli/commands/plan) · [Terraform · apply](https://developer.hashicorp.com/terraform/cli/commands/apply) | 保存计划后按计划执行，计划文件可能含敏感值 | 沿用 Updater 的计划与提交模式。主题发布或批删绑定影响摘要、账号和期限，计划只存脱敏引用 |

Laravel 12 的 Sanctum 支持令牌能力，策略还要检查用户与目标资源的关系。GEOFlow 可沿用这套分工，以 Web 的项目范围和业务规则作为基准，无需引入第二套角色系统

[Laravel · Sanctum](https://laravel.com/docs/12.x/sanctum) · [Laravel · Policies](https://laravel.com/docs/12.x/authorization)

## 6 先修正结果可信度，再按业务扩展

首个里程碑建议选“指定项目管理员完成一次任务管理”。它同时检验身份、项目、表单字段、异步执行和最终状态。各阶段均应同步交付 CLI、服务端、Skill 和测试

**建议从核对身份和项目开始**，保留现有 `whoami`，新增 `project list` 与 `--project` 明确作用域。用 `auth can-i tasks.enqueue` 携带任务标识和项目检查条件，缺发布权限时返回原因和安全的下一步。修改前展示变更字段，确认后按版本提交，通过管理入口入队，使用现有 `operation lookup` 核对入队收据，最终回读作业和业务结果。新增命令尚未交付

**Skill 需要区分执行结果**，用同一意图分别测试旧客户端、无权限和恢复挂起的情况。输出要区分未发送、已拒绝、已入队、部分生效、已完成与结果未知。默认仅展示脱敏的实例、账号、项目、请求标识和差异，保留机器可读错误。当前入队失败时标准错误流混有请求提示与 JSON，自动化解析需覆盖这一情形

[ManagementHandler.php:171](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Console/GeoFlowCli/ManagementHandler.php#L171) · [Entrypoint.php:51](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/app/Console/GeoFlowCli/Entrypoint.php#L51)

### 建议的交付顺序

下列批次按依赖和落地风险划分。前两批可以独立验证，后续按领域启用

| 顺序 | 主要交付 | 过关条件 |
|---|---|---|
| P0 · 立即 | CLI 与 Skill 维护者修订版本识别、登录示例、错误提示、任务字段预检。新增按次候选与优化回滚命令 | 新旧安装差异可见，未知字段零写入，回滚有版本校验、明确确认及回读 |
| P0 · 共用权限 | Core 团队统一项目与操作策略，新增项目列表、授权预检、可用性原因和完整任务保存 | 指定项目管理员只能访问自己的项目，自动发布额外校验通过，角色降级和成员移除立即生效 |
| P1 · 日常运营 | 补文章批量与回收站、专题、素材、知识、统计和线索。员工与客户先按各自权限开放查询 | 跨页总量、脱敏字段、导出文件和失败明细一致，客户只读与已发布限制生效 |
| P1 · 多站 | 渠道、托管站、城市分站、人工发布和链接池。完善上传下载与跨站结果跟踪 | 每个目标可回查，删除中禁止新投递，部分失败只续办未完成项 |
| P2 · 高风险 | 用户、令牌、AI 配置及工作台、站点、网址变更、发布回滚、审计与主机恢复 | 独立授权、过期计划、并发冲突、断线、恢复挂起和灾备演练均有验收记录 |

2026 年 11 月 7 日的全量升级方案估算 78 到 122 人日，基于 422 条路由。3.3.0 新增了项目边界和城市分站，内部能力又能复用，旧估算仅供追溯。建议安排两名工程师用 10 个工作日验证首条流程，预算上限 20 人日，限定为一个可管理项目、一个不可见对照项目、一类任务和两种管理员，结束后按剩余动作重新估算。该预算是建议上限，不承诺两周完成全量改造

**交互用户应能在 CLI 申请其 Web 可执行的每个动作**。日常自动化使用最小权限，发布、导出、删除、发放令牌和恢复按风险二次确认。首次认证、外部平台人工确认和 Core 不可达时的宿主机救援分别记录为外部依赖。禁止借由 CLI 直接执行任意服务器命令

### 怎样证明一个动作已经等权

同账号、同项目、同一初始数据分别从 Web 与 CLI 执行。写入使用两份相同初始快照，避免第一次操作改变第二次结果

| 验收项 | 操作与预期结果 |
|---|---|
| 准入与最小授权 | 五类账号分别跑允许和拒绝。非成员、空项目、停用、过期和降级场景应拒绝或返回同样的空集，不能新增可见记录 |
| 资源与字段 | 项目甲可导出、乙仅查看。比较列表 ID、总数、聚合、附件、字段和 CSV 内容，乙的记录不得进入导出结果 |
| 写入一致性 | 任务名称、渠道和城市策略全量回读。未知字段整单拒绝，两人使用同一旧版本时后写者收到冲突 |
| 撤权与恢复 | 排队后移除成员、执行中断线、同 ID 重放、同 ID 改参数、恢复后收据消失。核对无重复副作用，保留待核对状态 |
| 渠道与发布 | 保持分发租约和锁内影响校验。内置与安装主题各跑两轮草稿、预览、发布、回读、回滚，覆盖主站与托管站 |
| 安装与 Skill | 空环境用真实签名包安装，覆盖新旧 CLI 与新旧 Core。缺项、拒绝、超时和部分成功都能生成准确说明，不回退浏览器 |

完成度按“业务动作 × 账号情景 × 项目范围”计。每条可执行动作都要有允许、拒绝、关键副作用和回读证据。将受功能开关限制、缺少宿主机和未验收分开列出。动态 action 逐个展开，别名指向同一动作，停用与纯界面入口单列。新增未归类动作、授予 Web 之外的权限或缺关键回归证据均阻止该域标为完成

**按业务域逐步上线**，新增开关默认关闭，先在隔离实例做双端对照，再对选定实例只读核对版本、账号与可用动作。新策略失效时关闭相应写入口，保留旧命令、历史收据和查询。已经发布的内容或发送到第三方的请求需要逐项对账，应用版本回退无法撤销这些业务效果

## 7 逐项检查路由、操作和命令

检索结果显示当前注册关系。相关入口仅表示功能相近。Web 栏展示选取的路由中间件，对象和字段还会影响授权

附录见 [离线交互报告](GEOFlow-CLI-visual-report.html#index) 和 [覆盖数据](coverage.json)。后者的 previous_design_only 仅供对照 11 月草案。

## 8 本轮验证范围

基线为 2026 年 12 月 21 日的本地 main，提交 d5b1bccd，Core 3.3.0。以默认后台前缀复核工作区，再用该提交的隔离副本运行测试

### 测试通过说明了什么

两组 PHP 共 549 项、3,451 个断言。首次 13 项页面测试缺少 Vite 清单，隔离构建后整组重跑通过。未改业务代码

| 方法 | 结果 | 证明范围 |
|---|---|---|
| 路由与契约核对 | 565 条非第三方路由，457 条后台路由，74 个 v1 签名 | 公开前缀下导出一致。11 月方案与清单为工作区历史设计 |
| PHP · 第一组 | 378 项，2,216 个断言 | CLI、API、角色、项目范围、敏感路由、浏览器操作协议与管理升级 |
| PHP · 第二组 | 171 项，1,235 个断言 | AI 工作台、恢复、主题草稿、升级、项目与用户治理 |
| Skill 与安装 | 39 + 9 项 Python 测试，独立签名安装冒烟通过 | 临时签名密钥和本机模拟接口，覆盖安装、升级、登录、绑定、站点和退出 |
| 双端 HTTP 实测 | 5 类账号，20 次 Web 页面请求，9 组 CLI 登录配置 | 本地 Laravel、临时 SQLite、独立配置目录，队列不投递。旧版另测六个只读命令 |

[ci.yml:55](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/.github/workflows/ci.yml#L55) · [smoke.php:165](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/packages/geoflow-cli/smoke.php#L165) · [article_workflow_smoke.py:1](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/tests/Browser/article_workflow_smoke.py#L1) · [AdminProjectScopingTest.php:105](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/tests/Feature/AdminProjectScopingTest.php#L105) · [ApiManagementConnectionTest.php:32](https://github.com/yaojingang/GEOFlow/blob/d5b1bccd1090d5677bdb5bb46e4de0b97f983695/tests/Feature/ApiManagementConnectionTest.php#L32)

**本轮验证止于隔离环境**。线上版本和账号授权、正式包信任链、PostgreSQL 并发、实际队列、宿主机备份恢复、第三方投递与主题正式发布均未实测。未执行生产登录或写入，未升级本机 CLI、修改 Skill 或提交代码

复核时在干净副本运行 `php artisan route:list --except-vendor --json` 和 `ADMIN_BASE_PATH=geo_admin php scripts/export-management-coverage.php --check`。对照 `geoflow --help` 与 `bin/geoflow --help`，按方法和路径去重。首次检查遇到本地自定义前缀，改用公开前缀后通过。历史对照文件为 `docs/plans/2026-11-07-geoflow-full-admin-cli-coverage-design.json`，旧方案的权限假设需要按 3.3.0 重审
