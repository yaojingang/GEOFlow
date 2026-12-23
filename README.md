# GEOFlow 3.3.1

> Languages: [简体中文](README.md) | [English](docs/readme/README_en.md) | [日本語](docs/readme/README_ja.md) | [Español](docs/readme/README_es.md) | [Русский](docs/readme/README_ru.md) | [Português (BR)](docs/readme/README_pt_BR.md)

## 60 秒了解 GEOFlow

从可信知识到 AI 内容生产、质量门禁、人工审核与多站点分发，60 秒看懂企业官网的 GEO 运营流程。

https://github.com/user-attachments/assets/8dbbf34e-e9c1-4139-977a-8e78394e34d9

*中文介绍 · 60 秒*

---

> 面向企业官网的开源 GEO 智能运营系统

GEOFlow 把企业知识导入、AI 文章与专题生产、智能配图、质量门禁、人工审核、多站点分发和 AI 可见性分析接进一条运营链路。品牌、增长和内容团队可以用它建设企业官网、GEO 子频道、行业信源站或内部内容运营平台，在同一套后台管理资料来源、内容版本、发布结果和运营数据。

[快速开始](#快速开始) · [界面预览](#界面预览) · [核心能力](#geoflow-331-核心能力) · [文档中心](docs/README.md) · [3.0 升级教程](docs/deployment/GEOFLOW_V3_UPGRADE.md) · [蓝绿部署与自动迁移](docs/blue-green-deployment-usage.md) · [更新日志](docs/CHANGELOG.md) · [官方网站](https://www.geoflow.me)

[![Source version](https://img.shields.io/badge/source-3.3.1-2563eb)](version.json)
[![Latest release](https://img.shields.io/github/v/release/yaojingang/GEOFlow?display_name=tag)](https://github.com/yaojingang/GEOFlow/releases/latest)
[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777bb4)](https://www.php.net/)
[![CI](https://github.com/yaojingang/GEOFlow/actions/workflows/ci.yml/badge.svg)](https://github.com/yaojingang/GEOFlow/actions/workflows/ci.yml)
[![License](https://img.shields.io/badge/License-AGPL--3.0-blue.svg)](LICENSE)
[![GitHub stars](https://img.shields.io/github/stars/yaojingang/GEOFlow?style=social)](https://github.com/yaojingang/GEOFlow/stargazers)

> **版本说明：** 当前源码版本为正式版 `3.3.1`。精确版本见 [`version.json`](version.json)，发布包与对应升级说明见 [GitHub Releases](https://github.com/yaojingang/GEOFlow/releases)。`main` 持续接收后续更新，部署时请固定 Release 标签或经过审核的提交。

---

## GEOFlow 解决什么问题

企业开展 GEO 运营时，通常需要同时管理品牌知识、模型、内容生产、质量审核、官网工程、渠道发布和效果分析。工具分散会让资料来源、审核结论和发布结果难以追踪。

GEOFlow 把这些工作放进同一个管理后台：

```mermaid
flowchart LR
    A[可信知识与素材] --> B[AI 内容生产]
    B --> C[AI 质检门禁]
    C --> D[人工审核]
    D --> E1[企业官网]
    D --> E2[托管站点与分发渠道]
    D --> E3[人工发布与 Chrome 协作]
    E1 --> F[访问与 AI 可见度分析]
    E2 --> F
    E3 --> F
    F -. 运营反馈 .-> A
```

系统保留知识来源、任务配置、模型调用、质检证据、人工放行、发布状态和渠道日志，方便团队持续复盘和维护内容资产。

---

## 界面预览

<table>
  <tr>
    <td width="50%"><img src="resources/knowledge/ai-workspace/media/01-ai-workspace-start.webp" alt="GEOFlow Admin UI V3 图文帮助工作台" /><br /><sub>图文帮助工作台</sub></td>
    <td width="50%"><img src="resources/knowledge/ai-workspace/media/03-analytics-overview.webp" alt="GEOFlow Admin UI V3 数据中心" /><br /><sub>数据中心</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src="resources/knowledge/ai-workspace/media/05-task-list.webp" alt="GEOFlow Admin UI V3 任务管理" /><br /><sub>任务管理</sub></td>
    <td width="50%"><img src="resources/knowledge/ai-workspace/media/10-article-quality.webp" alt="GEOFlow Admin UI V3 文章 AI 质检" /><br /><sub>文章 AI 质检</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src="resources/knowledge/ai-workspace/media/19-hosted-sites.webp" alt="GEOFlow Admin UI V3 托管渠道站点" /><br /><sub>托管渠道站点</sub></td>
    <td width="50%"><img src="resources/knowledge/ai-workspace/media/20-manual-publication.webp" alt="GEOFlow Admin UI V3 人工发布工作台" /><br /><sub>人工发布工作台</sub></td>
  </tr>
</table>

这些脱敏界面来自 3.0 内置帮助素材，覆盖知识问答、任务调度、文章质检、托管站点、人工发布和数据分析等主要流程。

---

## GEOFlow 3.3.1 核心能力

| 能力 | 当前提供的工作方式 |
|------|-------------------|
| 可信知识与内容生产 | 导入 TXT、Markdown、DOCX、PDF 和 PPTX，管理知识库、标题、关键词、图片、作者、提示词和模型；支持向量检索、图片库智能配图及提示词实时测试 |
| AI 质量门禁 | 按知识证据、数据与引文、广告规则和发布语境检查文章，记录评分、原文定位、修改建议及历史结果；支持自动优化、按分数放行和人工审核 |
| 专题管理与持续维护 | 将已有文章组织为专题，支持 AI 生成、选文分组、审核发布和定期维护，提供标准卡片、阅读指南和时间汇总三种阅读布局 |
| 审核与运营协作 | 管理草稿、发布、回收站和批量导出；平台网页渠道将头条号、搜狐号和网易号分发转为人工工单，通过 Chrome 运营助手领取并提交回执 |
| 企业官网与多站点交付 | 输出 SEO 元信息、Open Graph、Schema、抓取发现文件和规范链接；支持模板包、短视频、托管站点、GEOFlow Agent、WordPress REST 和通用 HTTP API |
| 链接池与推荐投放 | 为主站与第一方托管站管理内链和经健康检查的外部链接，按分类、关键词和活动规则投放推荐，查看输出、可见和点击数据 |
| AI 可见性与日常运维 | 分析关键词采样、专题、信源、竞品、词云、访问及 AI 爬虫；独立 Updater 负责签名更新、完整备份、环境验收和恢复点回滚 |
| 团队与开发者入口 | Admin UI V3 支持六种语言、响应式布局、PWA 和图文帮助；API v1、CLI 与 Agent Skill 提供现有内容管理自动化、远程主题草稿和签名预览 |

部署并完成基础站点设置后，主站和托管站会自动提供 `/robots.txt`、`/sitemap.xml`、`/sitemap.txt` 和 `/llms.txt`。这些地址按当前站点、发布状态、索引开关、规范化文章链接和站点设置实时生成；GEOFlow Agent 目标站点包在安装时提供这四个地址，并在文章发布、删除和站点设置同步时自动刷新 XML 与文本地图及 `llms.txt`。页面的标题、描述、规范链接、Open Graph 和 JSON-LD 继续由公共前台层统一输出。

`robots.txt` 会自动限制后台、API、运行时调试、上传存储、搜索参数和图片文件的抓取，并拒绝 Facebook 分享抓取器；这些规则只管理爬虫访问意向，敏感数据仍须使用认证、授权和服务器访问控制保护。

### 3.3.1 汇总的近期更新

- 安全加固：加强城市分站、任务和 AI 管家的项目隔离，以及登录、令牌、目标站点程序包和一键部署的保护，建议所有站点升级。
- 任务调度：到期发布与文章生成分通道执行，生成按名额控制并发；供应商限流时自动等待，不消耗重试次数。
- 质检发布流程：编辑页显示发布进度和下一步，支持分级人工放行，判定禁止发布的文章仅超级管理员可以放行。
- 多用户四级权限与项目管理（SaaS V1）：新增超级管理员、管理员、员工与客户四级角色、项目管理中心与全局项目切换器，支持托管站点项目绑定、快捷客户建号以及数据中心、线索、文章、任务与专题的项目级隔离。
- 城市分站与任务仅生成草稿模式：新增城市分站管理与前台路由，任务支持仅生成草稿模式，便于先批量生成并人工审核后再发布。
- AI 工作台 DeepSeek Harness Agent 融合：引入独立 Harness 运行时与 HMAC 签名通信，支持多轮工具协作、会话持久化、附件处理与受保护操作确认流程。
- 站点模板 3.x 通用适配：模板包默认声明 `3.*`，统一直接校验与解包校验的历史主版本放宽规则，整个 3.x 系列保持通用适配，仅 4.0+ 大版本需重新适配。
- 后台控件、稳定性与依赖安全：统一后台下拉框间距并修复版本提示误报，将正文请求超时提升至 600 秒、补充 GLM Preview 思考预算与安全诊断，修复质检调度与分类筛选，并完成 Composer（主应用 + CLI）与 npm（`dompurify`）安全依赖更新。

- 专题管理与 AI 专题任务：支持文章二次组合、分组排序、批量创建、审核发布和定期维护，并接入首页、导航、文章回链与 Sitemap。
- 链接池：支持链接导入预检、推荐活动、站点开关、主题适配与回滚，以及推荐输出、读者可见和点击统计。
- 提示词实时测试：直接测试未保存草稿，结合知识库与选题流式生成正文，支持停止运行和带原文定位的 AI 诊断。
- 知识导入：知识库与企业知识新增 PDF、PPTX 文本提取，保留 TXT、Markdown 和 DOCX 支持；扫描件与纯图片文档需先完成 OCR。
- 智能配图：模型根据图片库备注和标签选择正文配图，按任务数量限制输出；未选图时使用间隔插入作为回退。
- 平台人工辅助发布：头条号、搜狐号和网易号通过人工工单、Chrome 运营助手及结果回执完成分发，最终发布由运营人员确认。
- AI 可见性：增加专题归类、信源与竞品证据、词云清洗，以及近 7 天成功采样标记和手动重采。
- 模板与前台：提供精选、我的模板和归档分区，支持经校验的短视频；模板包默认兼容 3.x，继续校验作者声明的最低版本和功能依赖。
- 发布与运行修复：完善文章批量操作、AI 评分放行和自动发布，修复火山方舟多模态向量接入，增加按主机启用的出站代理并更新安全依赖。

功能使用说明见[链接池与提示词测试](docs/operations/link-pool-and-prompt-test.md)、[知识文档导入](docs/knowledge-import.md)、[平台人工辅助发布](docs/distribution/platform-web-assisted-publishing.md)及 [AI 可见性](docs/ai-visibility-operations.md)。CLI 和 Skill 继续使用各自的预览版本，远程主题发布与回滚的当前范围见[远程管理说明](docs/api/remote-management-preview.md)。

完整变更见 [中文更新日志](docs/CHANGELOG.md) 和 [English changelog](docs/CHANGELOG_en.md)。

---

## 适用场景

| 场景 | 建议用法 | 重点能力 |
|------|----------|----------|
| 企业官网 GEO 运营 | 围绕产品、案例、FAQ、行业知识和品牌规则持续建设内容 | 企业知识库、任务、质检、官网发布、数据分析 |
| 官网 GEO 子频道 | 通过子域名或独立目录快速建立资讯、知识或解决方案频道 | 主题、栏目、SEO、内容调度、线索表单 |
| 行业信源站 | 围绕一个行业、主题或问题域维护可核验的长期内容资产 | RAG、审核、引用友好输出、sitemap、`llms.txt` |
| 内部内容运营平台 | 弱化公开前台，由品牌、增长和内容团队统一生产与审核 | 素材库、API、CLI、人工发布、权限和审计 |
| 多品牌与多站点 | 从一套后台管理多个站点、栏目或内容出口 | 托管站点、Agent、WordPress、通用 API、分发日志 |

GEOFlow 适合拥有真实业务资料、明确审核责任和持续运营计划的团队。知识库质量、人工判断和长期维护决定内容能否稳定获得用户与 AI 的信任。

---

## 安全与治理

| 范围 | 设计边界 |
|------|----------|
| 内容质量 | 知识证据、规则版本、评分、人工放行和结果过期均可追踪 |
| 账号与权限 | 管理入口按权限过滤，敏感操作由超级管理员控制，任务和人工发布保留状态历史 |
| 浏览器协作 | Chrome 扩展使用设备配对与最小权限 Token，不保存外部平台密码、Cookie 或 OAuth 凭证 |
| 出站请求 | URL 导入、分发、AI、主题参考和更新检查经过统一安全策略，限制私网访问、重定向和响应体大小 |
| 更新与恢复 | Updater 使用签名包、本地 Unix socket、环境验收、完整备份和恢复点，高风险请求要求二次验证 |
| 匿名统计 | 默认关闭；启用后只发送固定白名单字段，业务内容、账号、邮箱、域名、Cookie 和密钥不会进入载荷 |

安全设计、部署门禁和升级步骤以 [部署文档](docs/deployment/DEPLOYMENT.md) 与当前版本发布说明为准。

---

## 组件与运行环境

| 组件 | 当前源码版本或状态 | 说明 |
|------|-------------------|------|
| GEOFlow Core | `3.3.1` | Laravel 应用、管理后台、前台、API、队列和分发系统 |
| GEOFlow CLI | `0.4.0-preview.2` | 内置命令与独立 PHAR 预览版；远程草稿可用，主题发布尚未开放 |
| Chrome 运营助手 | `0.1.0` | 源码和打包产物位于 `browser-extension/` 与 `dist/browser-extension/` |
| GEOFlow Updater | 独立组件 | 使用与目标 Release 明确兼容的签名版本，参见 [geoflow-updater](https://github.com/yaojingang/geoflow-updater) |
| 目标站点 Agent | 按渠道生成 | 每个渠道可生成预配置 PHP 包，提供首页、详情页、静态资源、Schema、sitemap 和 `llms.txt` |

运行要求：

| 组件 | 要求 |
|------|------|
| PHP | 8.3 及以上，Docker 默认可使用 PHP 8.4 |
| 数据库 | PostgreSQL，推荐使用 pgvector 镜像或兼容扩展 |
| Redis | 用于队列、缓存和运行状态 |
| Node.js | 用于前端资源构建，CI 使用 Node.js 22 |
| 容器部署 | Docker Compose，生产使用 Nginx 与 php-fpm |

---

## 快速开始

### Docker 开发与体验

```bash
git clone https://github.com/yaojingang/GEOFlow.git
cd GEOFlow
cp .env.example .env
docker compose build
docker compose up -d --remove-orphans
```

- 前台默认地址：`http://localhost:18080`
- 后台默认地址：`http://localhost:18080/geo_admin/login`
- 端口由 `APP_PORT` 控制，后台前缀由 `ADMIN_BASE_PATH` 控制
- 首次启动由 `init` 服务完成数据库迁移和空库安装

开发环境的默认管理员配置见 [部署文档](docs/deployment/DEPLOYMENT.md)。生产环境应显式设置管理员密码、HTTPS、Cookie 安全策略和反向代理配置。

### Docker 生产部署

生产环境使用 `docker-compose.prod.yml`，由 Nginx 和 php-fpm 提供 Web 服务。部署前请准备 `.env.prod`、数据库备份策略、HTTPS、持久化目录和运行进程管理：

```bash
cp .env.prod.example .env.prod

docker compose --env-file .env.prod -f docker-compose.prod.yml build
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d postgres redis
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d init
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d --wait ai-quality-deadlines-queue
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d --remove-orphans app web queue ai-quality-queue ai-quality-backfill-queue ai-quality-deadlines-queue ai-optimization-queue knowledge-queue scheduler reverb generation-queue
```

完整的生产部署、健康检查、反向代理和故障恢复说明见 [`docs/deployment/DEPLOYMENT.md`](docs/deployment/DEPLOYMENT.md)。

### 从 2.x 升级

升级前需要备份数据库、`.env`、上传目录和 `storage`，随后停机排空旧进程，执行迁移、前端构建和运行进程重启。早期 2.x 版本还需完成受管图片 readiness 与安全审计。托管站点应在泛 DNS、通配符 TLS、可信代理和 Nginx 配置完成后启用。

已有部署请完整执行 [停机排空与安全迁移协议](docs/deployment/DEPLOYMENT.md)，避免直接运行 `git pull` 后重建容器。正式版本的精确升级命令和组件兼容关系以对应 GitHub Release 为准。

逐步操作见 [3.0 升级教程](docs/deployment/GEOFLOW_V3_UPGRADE.md)，包含普通 Docker 部署与已接入 Updater 的两种路径、备份、数据回填、验收和恢复说明；也可从 [Wiki](https://github.com/yaojingang/GEOFlow/wiki/v3.0.0-升级教程) 阅读。

---

## 开发者入口

### GEOFlow CLI

`bin/geoflow` 通过 API v1 管理目录、任务、执行记录、素材和文章，支持安全配置、登录、JSON 文件或 stdin、删除确认和结构化错误。

[CLI 中文文档](docs/GEOFLOW_CLI.md) | [CLI English guide](docs/GEOFLOW_CLI_en.md)

### GEOFlow Agent Skill

仓库内置统一的 [GEOFlow Agent Skill](.agents/skills/geoflow/)，覆盖 Laravel 开发、后台运营、网站前台、主题模板、渠道站点和旧版迁移。支持 Agent Skills 的工具打开仓库后可以直接发现它；Codex 用户可通过 `$geoflow` 调用。

安装与回滚说明见 [Skill README](.agents/skills/geoflow/README.md)。

### 开发与测试

```bash
composer install
npm ci
npm run build
composer test
npm run test:analytics
vendor/bin/pint --test
```

贡献代码前请阅读 [贡献指南](CONTRIBUTING.md)。

---

## 开源协议与商业授权

GEOFlow 当前版本采用 [GNU Affero General Public License v3.0](LICENSE)。此前按 Apache-2.0 发布的版本继续适用原许可证，历史文本保存在 [`docs/licenses/Apache-2.0.txt`](docs/licenses/Apache-2.0.txt)。

**个人和企业均可免费使用 GEOFlow 开源版，也可以用于商业用途。** 在遵守 AGPL-3.0 的前提下，下列场景无需另购 GEOFlow 商业许可；公司内部使用、为客户提供服务或对服务收费，本身都不会产生购买商业许可的要求。

| 使用场景 | 授权说明 |
|----------|----------|
| 个人学习、研究、教学、功能评估与测试 | 可免费使用、部署和修改 |
| 公司内部知识管理、内容生产、AI 质检与团队协作 | 可免费部署供员工使用，营利性企业同样适用 |
| 运营自己的企业官网、品牌站、GEO 子频道或行业信源站 | 可免费使用，支持商业运营 |
| 代理公司、工作室或咨询团队为客户提供内容生产与代运营服务 | 可免费使用，也可以收取内容制作、咨询和运营服务费 |
| 为客户提供部署、培训、维护或二次开发交付 | 可免费使用并收取服务费；交付软件副本时需履行适用的 AGPL 分发与源码提供义务 |
| 基于 GEOFlow 提供托管服务或在线服务（SaaS） | 可免费使用并对服务收费；修改版通过网络提供服务时，需向交互用户提供完整对应源码的免费获取方式 |
| 二次开发、再分发，以及遵守 AGPL 的品牌定制或 OEM 交付 | 可免费使用；需保留必要声明并履行适用的同许可证与源码提供义务，商标权需另行确认 |
| 需要豁免 AGPL 源码提供等义务，例如在相关义务适用时仍要求代码闭源的白标、OEM 或专有集成方案 | 向版权所有者申请单独的商业许可，按双方签署的协议使用 |

使用前请留意：

- **企业内部使用也应遵守适用条款。** 如果修改后的 GEOFlow 供员工通过网络交互使用，应按 AGPL 第 13 条向这些用户显著提供完整对应源码的免费获取方式；对外提供修改版网络服务也适用该要求。源码提供对象取决于具体使用与分发方式，许可证不要求统一上传到公开的 GitHub 仓库，也不能限制接收者依法享有的再分发权利。
- **业务资料与软件源码分开判断。** 独立的知识库资料、客户数据和生成的文章，通常不会仅因使用 GEOFlow 而需要按 AGPL 公开；若输出包含受许可证覆盖的程序代码或其他作品，应按具体内容判断。
- **免费指软件许可费。** 服务器、域名、模型 API 调用、第三方服务以及另行采购的技术支持费用由使用方承担。

以上是现有许可证的场景说明，不新增许可例外。具体权利和义务以 [LICENSE](LICENSE) 为准；可参阅 [AGPL 第 13 条](https://www.gnu.org/licenses/agpl-3.0.html#section13) 和 [GNU 关于程序输出的说明](https://www.gnu.org/licenses/gpl-faq.en.html#WhatCaseIsOutputGPL)。复杂的闭源集成或多主体交付方案建议先做法律评估。

商业授权可先通过 [GitHub Issue](https://github.com/yaojingang/GEOFlow/issues/new) 联系版权所有者。Issue 内容会公开显示，请勿提交合同、报价、客户资料或其他敏感信息，初步联系后可转为私下沟通。具体授权义务以许可证和双方签署的协议为准。

外部贡献者保留其贡献版权，同时需要在合并前接受 [GEOFlow Contributor License Agreement v1.0](CLA.md)，使项目可以持续提供 AGPL 开源版本和单独的商业授权。

### 匿名使用统计

匿名使用统计默认关闭。部署方同时启用开关并配置 HTTPS 采集地址后，已登录后台页面每天最多发送一次活跃事件，字段限定为随机实例 ID、管理员不可逆摘要、GEOFlow 版本和事件类型。

```dotenv
GEOFLOW_TELEMETRY_ENABLED=false
```

域名、页面路径、管理员账号、邮箱、文章内容、Cookie、`APP_KEY` 和业务密钥不会进入上报载荷；采集地址为空时不会产生请求。

---

## 多语言文档

- [English README](docs/readme/README_en.md)
- [日本語 README](docs/readme/README_ja.md)
- [Español README](docs/readme/README_es.md)
- [Русский README](docs/readme/README_ru.md)
- [Português (BR) README](docs/readme/README_pt_BR.md)

---

## Star 趋势

[![Star History Chart](https://star-history.dera.page/svg?repos=yaojingang/GEOFlow&type=Date)](https://star-history.dera.page/#yaojingang/GEOFlow&Date)
