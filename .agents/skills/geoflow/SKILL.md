---
name: geoflow
description: Operate/develop GEOFlow CLI/Laravel/admin/API, topics/专题 and topic tasks, 账号目录、灰度与回退、管理员账号与审计、API 令牌、安全设置与系统升级、站点设置与首页、主题包导入导出与复刻、数据看板与统计、AI 可见度与竞品、分发渠道与密钥、托管站、城市分站与分站内容、链接池与推荐活动、企业知识库与知识治理、事实审核与证据、AI 配置与提示词、AI 工作台会话与附件、项目与成员管理、五类账号授权、线索与表单管理及导出、文章编辑审核与发布、专题版本与批量管理、素材库与分类、人工发布、网址导入与变更、按次优化与回滚、个人设置与浏览器设备、普通和专题任务生命周期、城市分站任务, theme libraries/replication, sites/leads/Agent, channel sync and legacy yao-geoflow-cli/design/template migration. Use for source-free previews, planned Updater operations and receipt recovery. Discover capabilities. Exclude unrelated work, SQL shortcuts, invented routes, auth bypass, secrets and unapproved live/destructive actions.
---

# GEOFlow

## Account operations

For admin accounts, audit logs, API tokens, security settings, system updates, site settings, theme management, dashboard metrics, analytics, AI visibility, distribution channels, hosted sites, city subsites, subsite content, link pools, knowledge bases, fact governance, AI models, prompts, providers, AI workspace conversations and attachments, articles, topics, authors, categories, media and keyword/title libraries, manual publishing, URL imports and changes, account-scoped projects, membership, lead forms and submissions, exports, per-run article optimization, personal settings, browser devices, article and topic tasks, follow [account task workflow](references/account-task.md) first. Use the [operation index](references/account-index.json) for discovery. Check the live account catalog and target before acting. Use only the bound CLI and the packaged helper. Never fall back to Web, direct API, a broader token, or a different profile. Keep saving and enqueueing separate. Require matching approved plans, request IDs and readback.

## Route

Instance: installed `geoflow` help/profile, `whoami`, `capabilities`, `doctor`; [CLI](references/remote-cli-workflow.md). Source optional; edits: `scripts/discover_geoflow_workspace.py <workspace>`.

- `development`: [workflow](references/development-workflow.md), [discovery](references/system-capability-discovery.md).
- `operations`: [Updater](references/remote-updater-workflow.md), [boundaries](references/operation-boundary.md), [commands](references/command-map.md), [capabilities](references/geoflow-current-capability-map.md).
- `public_frontend`: [resources](references/frontend-resource-index.md), [site map](references/geoflow-frontend-map.md).
- `channel_frontend`: [resources](references/frontend-resource-index.md), [contract](references/channel-frontend-contract.md).
- `legacy_migration`: [templates](references/legacy-template-migration.md), [skill IDs](references/legacy-skill-id-migration.md).

[Topics/tasks/themes](references/topic-workflow.md), [libraries](references/theme-edit-workflow.md).

## Boundaries

One mode: source/tests→development; runtime writes→operations; themes/payloads→frontend. Forms/sync/activation/publication need authorization. Discover→implement→verify→authorized finalize.

- Follow repository rules/tests; preserve auth, CSRF, scopes, contracts, readback and secret redaction.
- Helpers: macOS/Linux/WSL, Python 3.10+, Bash; preflight curl; live channel PHP/artisan. Missing tools: read-only discovery, name unverified layers.
- Use the client/instance capability intersection. Use account operations for installed themes and packages. Keep remote draft previews separate. Check account whoami for the current action catalog and verify resource access on each operation. Report gaps and never invent routes or substitute uploads.
- Keep enqueue request IDs. No receipt, including prepared-journal 404, authorizes replay: reconcile business state before an explicitly authorized new request. Lost draft create/change responses: inspect state before retry.
- Account Updater uses the super admin session. Standalone Updater requires explicit updater scopes. Keep both request IDs, the host plan and receipts. Reconcile held work before claiming success.
- Native edits: explicit code scope and password reauthentication; protected secret input.
- Separate preview/import/sync/activation/publication/update/rollback. High-risk actions: exact target and explicit authorization.
- Report mode/redacted identity, changes/checks, state/limits.
