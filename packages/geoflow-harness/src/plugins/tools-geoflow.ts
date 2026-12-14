import type { HarnessContext, HarnessPlugin } from '../core/context.ts'
import type { ToolRegistry } from '../core/tools.ts'
import type { ChartSpec, TodoItem, ToolExecutionContext } from '../core/types.ts'
import { runAnalyticsSandbox, type SandboxLimits } from '../sandbox/code-runtime.ts'
import type { LaravelInternalClient } from './laravel-client.ts'

export const SANDBOX_BINDING_NAMES = [
  'dashboardOverview',
  'contentMetrics',
  'siteAnalytics',
  'leadFunnel',
  'distributionHealth',
  'geoOverview',
  'listTasks',
  'listArticles',
  'listTopics',
  'listLeads',
  'listDistributionPosts',
  'listAiVisibilityChecks',
  'listProjects',
  'listLinkPoolSites',
  'listMaterialLibraries',
] as const

interface CapabilityResponse {
  ok: boolean
  tool: string
  action: string
  untrusted_external?: boolean
  data: Record<string, unknown>
  related_features?: Array<Record<string, unknown>>
}

function isChartSpec(value: unknown): value is ChartSpec {
  if (!value || typeof value !== 'object') {
    return false
  }
  const obj = value as Record<string, unknown>
  return (
    (obj.type === 'bar' || obj.type === 'line' || obj.type === 'pie' || obj.type === 'table') &&
    typeof obj.title === 'string' &&
    obj.title.trim() !== ''
  )
}

function extractChartsFromSandboxValue(value: unknown): ChartSpec[] {
  if (!value || typeof value !== 'object') {
    return []
  }
  const obj = value as Record<string, unknown>
  const found: ChartSpec[] = []
  if (isChartSpec(obj)) {
    found.push(obj)
  }
  if (isChartSpec(obj.chart)) {
    found.push(obj.chart)
  }
  if (Array.isArray(obj.charts)) {
    for (const item of obj.charts) {
      if (isChartSpec(item)) {
        found.push(item)
      }
    }
  }
  return found.slice(0, 6)
}

export interface ToolsPluginConfig {
  sandboxLimits?: Partial<SandboxLimits>
}

export const toolsGeoflowPlugin: HarnessPlugin<ToolsPluginConfig> = {
  name: '@geoflow/dsh-tools-geoflow',
  apply(ctx: HarnessContext, config?: ToolsPluginConfig): void {
    const tools = ctx.get<ToolRegistry>('tools')
    const client = ctx.get<LaravelInternalClient>('laravelClient')

    const invokeCapability = async (
      tool: string,
      action: string,
      args: Record<string, unknown>,
      execCtx: ToolExecutionContext,
    ) => {
      const response = await client.json<CapabilityResponse>(
        'POST',
        '/internal/ai-harness/capabilities/invoke',
        {
          actor: execCtx.actor,
          conversation_id: execCtx.conversationId,
          tool,
          action,
          arguments: args,
        },
        execCtx.signal,
      )
      const dataObj = response.data && typeof response.data === 'object' ? response.data : {}
      const downloadCards =
        dataObj.download_card && typeof dataObj.download_card === 'object'
          ? [dataObj.download_card as Record<string, unknown>]
          : undefined
      const jobProgress =
        dataObj.job_ref && typeof dataObj.job_ref === 'object'
          ? [dataObj.job_ref as Record<string, unknown>]
          : undefined

      return {
        ok: true,
        data: response.data,
        untrustedExternal: Boolean(response.untrusted_external),
        relatedFeatures: response.related_features,
        downloadCards,
        jobProgress,
      }
    }

    tools.register({
      name: 'geoflow_context_help',
      description:
        '查询当前管理员身份与权限上下文、后台功能帮助文档、项目列表、切换项目作用域或查看最近访问记录。',
      parameters: {
        type: 'object',
        properties: {
          action: {
            type: 'string',
            enum: ['whoami_and_context', 'search_help', 'list_projects', 'switch_project_scope', 'recent_activity'],
            description: '操作类型',
          },
          query: { type: 'string', description: '当 action=search_help 时的关键词或问题' },
          project_id: {
            type: ['integer', 'null'],
            description: '当 action=switch_project_scope 时的目标项目 ID，传 null 表示切回全部可见项目',
          },
          limit: { type: 'integer', description: '可选条数上限' },
        },
        required: ['action'],
      },
      presentCall: (args) => {
        const action = String(args.action ?? 'whoami_and_context')
        const map: Record<string, string> = {
          whoami_and_context: '读取当前管理员权限与项目上下文',
          search_help: `检索后台功能帮助「${String(args.query ?? '').slice(0, 24)}」`,
          list_projects: '列出可见项目列表',
          switch_project_scope: `切换项目作用域（${args.project_id ?? '全部项目'}）`,
          recent_activity: '查看最近访问页面记录',
        }
        return { label: '上下文与帮助', summary: map[action] ?? `调用 ${action}`, kind: 'read' }
      },
      presentResult: (_args, result) => ({
        label: '上下文与帮助',
        summary: result.ok ? '已获取上下文/帮助信息' : `查询失败：${result.error ?? '未知错误'}`,
        kind: 'read',
      }),
      execute: (args, execCtx) =>
        invokeCapability('geoflow_context_help', String(args.action ?? 'whoami_and_context'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_dashboard_analytics',
      description:
        '查询 GEOFlow 后台仪表盘与六维数据分析指标：总览、内容产出与质量、站点流量与爬虫、线索转化漏斗、分发渠道健康度、GEO 概览。',
      parameters: {
        type: 'object',
        properties: {
          action: {
            type: 'string',
            enum: [
              'dashboard_overview',
              'content_metrics',
              'site_analytics',
              'lead_funnel',
              'distribution_health',
              'geo_overview',
            ],
            description: '分析维度',
          },
          days: { type: 'integer', description: '时间窗口天数（默认 30，范围 1-90）' },
        },
        required: ['action'],
      },
      presentCall: (args) => {
        const action = String(args.action ?? 'dashboard_overview')
        const days = args.days ? `（近 ${args.days} 天）` : ''
        const map: Record<string, string> = {
          dashboard_overview: `读取仪表盘核心总览${days}`,
          content_metrics: `统计内容产出与质量指标${days}`,
          site_analytics: `分析站点流量与爬虫访问${days}`,
          lead_funnel: `分析线索收集与转化漏斗${days}`,
          distribution_health: `检查分发渠道健康与发布趋势${days}`,
          geo_overview: `读取 GEO 引擎提及与引用概览${days}`,
        }
        return { label: '仪表盘与数据分析', summary: map[action] ?? `读取 ${action}`, kind: 'analytics' }
      },
      presentResult: (_args, result) => ({
        label: '仪表盘与数据分析',
        summary: result.ok ? '已获取统计分析数据' : `统计查询失败：${result.error ?? '未知错误'}`,
        kind: 'analytics',
      }),
      execute: (args, execCtx) =>
        invokeCapability('geoflow_dashboard_analytics', String(args.action ?? 'dashboard_overview'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_ai_visibility',
      description:
        '（仅超管）查询 AI 搜索引擎可见性诊断数据：多引擎汇总、单次检测详情、引用信源分析、品牌趋势、竞品对比。',
      parameters: {
        type: 'object',
        properties: {
          action: {
            type: 'string',
            enum: ['engine_summary', 'check_detail', 'citation_sources', 'brand_trend', 'competitor_comparison'],
            description: '诊断维度',
          },
          days: { type: 'integer', description: '时间窗口天数（默认 30）' },
          check_id: { type: 'integer', description: '当 action=check_detail 时的检测记录 ID' },
          limit: { type: 'integer', description: '返回条数上限' },
        },
        required: ['action'],
      },
      presentCall: (args) => {
        const action = String(args.action ?? 'engine_summary')
        const map: Record<string, string> = {
          engine_summary: '汇总 AI 搜索引擎品牌提及率与覆盖度',
          check_detail: `读取 AI 可见性检测详情 #${String(args.check_id ?? '')}`,
          citation_sources: '分析 AI 回答引用信源分布',
          brand_trend: '读取品牌提及率与引用趋势',
          competitor_comparison: '对比品牌与竞品在 AI 引擎中的表现',
        }
        return { label: 'AI 可见性诊断', summary: map[action] ?? `读取 ${action}`, kind: 'analytics' }
      },
      presentResult: (_args, result) => ({
        label: 'AI 可见性诊断',
        summary: result.ok ? '已获取 AI 可见性诊断结果' : `诊断查询失败：${result.error ?? '未知错误'}`,
        kind: 'analytics',
      }),
      execute: (args, execCtx) =>
        invokeCapability('geoflow_ai_visibility', String(args.action ?? 'engine_summary'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_data_sandbox',
      description: [
        '在隔离 Worker 线程沙箱中执行一段 async JavaScript/TypeScript 代码进行跨模块数据关联、聚合、排序、比率计算并生成可视化图表。',
        `沙箱内注入了只读异步对象 geoflow，可用方法：${SANDBOX_BINDING_NAMES.join(', ')}。`,
        '返回值中若包含 `chart` 或 `charts`（格式：{ type: "bar"|"line"|"pie"|"table", title, labels?, series?: [{ name, values }], columns?, rows? }），前端将自动渲染交互式图表或表格。',
      ].join('\n'),
      parameters: {
        type: 'object',
        properties: {
          title: { type: 'string', description: '本次沙箱分析的简短说明（展示在前端工具卡片中）' },
          code: {
            type: 'string',
            description: 'async 函数体内的 JS/TS 代码，可直接 await geoflow.xxx(...) 并 return 聚合结果',
          },
        },
        required: ['code'],
      },
      presentCall: (args) => ({
        label: '数据分析沙箱',
        summary: String(args.title ?? '').trim() || '在隔离沙箱中执行跨模块数据聚合计算',
        kind: 'sandbox',
      }),
      presentResult: (args, result) => {
        const title = String(args.title ?? '').trim() || '数据分析沙箱'
        return {
          label: '数据分析沙箱',
          summary: result.ok ? `${title}：计算完成` : `${title}：${result.error ?? '执行失败'}`,
          kind: 'sandbox',
        }
      },
      execute: async (args, execCtx) => {
        const code = String(args.code ?? '')
        if (!code.trim()) {
          return { ok: false, data: null, error: '沙箱代码不能为空。' }
        }
        const sandboxResult = await runAnalyticsSandbox(
          code,
          [...SANDBOX_BINDING_NAMES],
          async (binding, bindingArgs) => {
            const res = await client.json<{ ok: boolean; data: unknown }>(
              'POST',
              '/internal/ai-harness/sandbox/read',
              {
                actor: execCtx.actor,
                conversation_id: execCtx.conversationId,
                binding,
                args: bindingArgs,
              },
              execCtx.signal,
            )
            return res.data
          },
          config?.sandboxLimits,
          execCtx.signal,
        )

        if (!sandboxResult.ok) {
          return {
            ok: false,
            data: { logs: sandboxResult.logs, binding_calls: sandboxResult.bindingCalls },
            error: sandboxResult.error ?? '沙箱执行失败',
          }
        }

        const charts = extractChartsFromSandboxValue(sandboxResult.value)
        return {
          ok: true,
          data: {
            result: sandboxResult.value,
            logs: sandboxResult.logs,
            binding_calls: sandboxResult.bindingCalls,
          },
          untrustedExternal: true,
          charts: charts.length > 0 ? charts : undefined,
        }
      },
    })

    tools.register({
      name: 'todo_write',
      description: '维护并更新当前多步骤分析任务的实时进度清单，帮助管理员清晰看到执行步骤。',
      parameters: {
        type: 'object',
        properties: {
          items: {
            type: 'array',
            items: {
              type: 'object',
              properties: {
                id: { type: 'string' },
                content: { type: 'string' },
                status: { type: 'string', enum: ['pending', 'in_progress', 'completed', 'cancelled'] },
              },
              required: ['id', 'content', 'status'],
            },
          },
        },
        required: ['items'],
      },
      presentCall: (args) => {
        const count = Array.isArray(args.items) ? args.items.length : 0
        return { label: '任务进度', summary: `更新任务清单（${count} 项）`, kind: 'todo' }
      },
      presentResult: (_args, result) => ({
        label: '任务进度',
        summary: result.ok ? '已同步任务进度' : `更新失败：${result.error ?? ''}`,
        kind: 'todo',
      }),
      execute: async (args, execCtx) => {
        const rawItems = Array.isArray(args.items) ? args.items : []
        const items: TodoItem[] = rawItems.slice(0, 20).map((item, idx) => {
          const obj = (item && typeof item === 'object' ? item : {}) as Record<string, unknown>
          const status = obj.status
          const validStatus: TodoItem['status'] =
            status === 'in_progress' || status === 'completed' || status === 'cancelled' ? status : 'pending'
          return {
            id: String(obj.id ?? `step-${idx + 1}`),
            content: String(obj.content ?? ''),
            status: validStatus,
          }
        })
        execCtx.setTodos(items)
        return { ok: true, data: { items } }
      },
    })

    // --- Phase 2: Human-in-the-loop interaction tools ---
    tools.register({
      name: 'ask_user_question',
      description: '当缺少关键业务参数或需要管理员做出决策选择时，向管理员展示单选/多选追问卡片并等待回复。',
      riskTier: 'T0',
      parameters: {
        type: 'object',
        properties: {
          title: { type: 'string', description: '追问卡片标题' },
          question: { type: 'string', description: '具体问题说明' },
          multi_select: { type: 'boolean', description: '是否允许多选' },
          options: {
            type: 'array',
            items: {
              type: 'object',
              properties: {
                value: { type: 'string' },
                label: { type: 'string' },
                description: { type: 'string' },
              },
              required: ['value', 'label'],
            },
          },
        },
        required: ['title', 'question', 'options'],
      },
      presentCall: (args) => ({
        label: '等待管理员选择',
        summary: String(args.title ?? '需要补充确认'),
        kind: 'interaction',
      }),
      presentResult: (_args, result) => ({
        label: '管理员已回复',
        summary: result.ok ? '已收到管理员选择' : `已取消：${result.error ?? ''}`,
        kind: 'interaction',
      }),
      execute: async (args, execCtx) => {
        const decision = await execCtx.requestInteraction({
          kind: 'question',
          title: String(args.title ?? '请确认以下选项'),
          summary: String(args.question ?? ''),
          toolName: 'ask_user_question',
          payload: {
            question: String(args.question ?? ''),
            multi_select: Boolean(args.multi_select),
            options: Array.isArray(args.options) ? args.options : [],
          },
        })
        if (decision.decision === 'rejected') {
          return { ok: false, data: null, error: '管理员取消了本次提问。' }
        }
        return { ok: true, data: decision.payload }
      },
    })

    tools.register({
      name: 'submit_plan_review',
      description: '在执行多步骤后台写操作前，向管理员提交清晰的执行方案审阅卡片，待批准后再逐步执行。',
      riskTier: 'T0',
      parameters: {
        type: 'object',
        properties: {
          title: { type: 'string', description: '方案标题' },
          summary: { type: 'string', description: '方案概述与影响范围' },
          steps: {
            type: 'array',
            items: { type: 'string' },
            description: '预计执行步骤清单',
          },
        },
        required: ['title', 'steps'],
      },
      presentCall: (args) => ({
        label: '提交执行方案审阅',
        summary: String(args.title ?? '等待批准执行方案'),
        kind: 'interaction',
      }),
      presentResult: (_args, result) => ({
        label: '方案审阅结果',
        summary: result.ok ? '管理员已批准方案' : '管理员未批准方案',
        kind: 'interaction',
      }),
      execute: async (args, execCtx) => {
        const decision = await execCtx.requestInteraction({
          kind: 'plan_review',
          title: String(args.title ?? '执行方案审阅'),
          summary: String(args.summary ?? ''),
          toolName: 'submit_plan_review',
          payload: {
            steps: Array.isArray(args.steps) ? args.steps : [],
          },
        })
        if (decision.decision !== 'approved') {
          return { ok: false, data: decision.payload, error: '管理员未批准该执行方案。' }
        }
        return { ok: true, data: { approved: true, ...decision.payload } }
      },
    })

    // --- Phase 2: Core content domain tools ---
    tools.register({
      name: 'geoflow_projects',
      description: '查询或管理 GEOFlow 项目（列表、详情、创建、编辑、归档/激活）。写操作自动触发 T2 确认。',
      riskTier: (args) => (['list', 'detail'].includes(String(args.action ?? '')) ? 'T0' : 'T2'),
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['list', 'detail', 'create', 'update', 'toggle_status'] },
          project_id: { type: 'integer' },
          name: { type: 'string' },
          slug: { type: 'string' },
          description: { type: 'string' },
          status: { type: 'string', enum: ['active', 'archived'] },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '项目管理', summary: `项目管理：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_projects', String(args.action ?? 'list'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_tasks',
      description: '查询或操作内容生产任务（列表、详情、执行日志、创建草稿、启动、停止、立即入队、移入回收站）。',
      riskTier: (args) => {
        const a = String(args.action ?? 'list')
        if (['list', 'detail', 'jobs'].includes(a)) return 'T0'
        if (a === 'create_draft') return 'T1'
        return 'T2'
      },
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['list', 'detail', 'create_draft', 'start', 'stop', 'enqueue', 'delete', 'jobs'] },
          task_id: { type: 'integer' },
          status: { type: 'string' },
          page: { type: 'integer' },
          per_page: { type: 'integer' },
          limit: { type: 'integer' },
          data: { type: 'object' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({
        label: '任务中心',
        summary: `任务操作：${String(args.action ?? '')}${args.task_id ? ` #${args.task_id}` : ''}`,
        kind: 'write',
      }),
      execute: (args, execCtx) => invokeCapability('geoflow_tasks', String(args.action ?? 'list'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_articles',
      description: '查询或操作文章（列表、详情、新建草稿、编辑、发布、定时、暂缓、移入回收站、导出 Markdown ZIP 下载卡）。',
      riskTier: (args) => {
        const a = String(args.action ?? 'list')
        if (['list', 'detail', 'export_markdown_zip'].includes(a)) return 'T0'
        if (a === 'create_draft') return 'T1'
        return 'T2'
      },
      parameters: {
        type: 'object',
        properties: {
          action: {
            type: 'string',
            enum: ['list', 'detail', 'create_draft', 'update', 'publish', 'schedule', 'hold', 'trash', 'export_markdown_zip'],
          },
          article_id: { type: 'integer' },
          article_ids: { type: 'array', items: { type: 'integer' } },
          workflow_version: { type: 'integer' },
          status: { type: 'string' },
          search: { type: 'string' },
          risk_override_reason: { type: 'string' },
          data: { type: 'object' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({
        label: '文章管理',
        summary: `文章操作：${String(args.action ?? '')}${args.article_id ? ` #${args.article_id}` : ''}`,
        kind: 'write',
      }),
      execute: (args, execCtx) => invokeCapability('geoflow_articles', String(args.action ?? 'list'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_article_quality',
      description: '查询文章 AI 质检与优化状态，或触发重检、应用候选优化、回滚优化。',
      riskTier: (args) => (String(args.action ?? 'status') === 'status' ? 'T0' : 'T2'),
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['status', 'recheck', 'apply_optimization', 'rollback_optimization'] },
          article_id: { type: 'integer' },
          run_id: { type: 'integer' },
          candidate_hash: { type: 'string' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: 'AI 质检与优化', summary: `质检/优化：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_article_quality', String(args.action ?? 'status'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_topics',
      description: '查询或操作专题（列表、详情预览、发布、撤回）。',
      riskTier: (args) => (['list', 'detail'].includes(String(args.action ?? 'list')) ? 'T0' : 'T2'),
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['list', 'detail', 'publish', 'withdraw'] },
          topic_id: { type: 'integer' },
          expected_version: { type: 'integer' },
          limit: { type: 'integer' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '专题管理', summary: `专题操作：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_topics', String(args.action ?? 'list'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_materials',
      description: '查询或管理素材库（总览、列表、新建库、批量新增条目、触发标题库 AI 批量生题）。',
      riskTier: (args) => {
        const a = String(args.action ?? 'summary')
        if (['summary', 'list'].includes(a)) return 'T0'
        if (a === 'add_items') return 'T1'
        return 'T2'
      },
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['summary', 'list', 'create_library', 'add_items', 'trigger_title_generation'] },
          type: { type: 'string', enum: ['keywords', 'titles', 'images', 'categories', 'authors'] },
          library_id: { type: 'integer' },
          items: { type: 'array', items: { type: 'object' } },
          data: { type: 'object' },
          page: { type: 'integer' },
          per_page: { type: 'integer' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '素材中心', summary: `素材操作：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_materials', String(args.action ?? 'summary'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_knowledge',
      description: '查询或管理知识库（列表、新建、消费暂存附件导入文档、触发向量切片同步、原子事实统计）。',
      riskTier: (args) => {
        const a = String(args.action ?? 'list')
        if (['list', 'facts_summary'].includes(a)) return 'T0'
        if (a === 'create') return 'T1'
        return 'T2'
      },
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['list', 'create', 'ingest_attachment', 'sync_chunks', 'facts_summary'] },
          knowledge_base_id: { type: 'integer' },
          attachment_id: { type: 'string' },
          name: { type: 'string' },
          description: { type: 'string' },
          content: { type: 'string' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '知识库管理', summary: `知识库操作：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_knowledge', String(args.action ?? 'list'), args, execCtx),
    })

    // --- Phase 3: Distribution, Subsites, Hosted Sites, Manual Pub, Link Pool, Leads & Site/Themes ---
    tools.register({
      name: 'geoflow_subsite_contents',
      description: '查询或覆写城市分站文章 TDK/正文与城市介绍。',
      riskTier: (args) => (String(args.action ?? 'list_articles') === 'list_articles' ? 'T0' : 'T2'),
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['list_articles', 'update_article_override', 'update_city_intro'] },
          city_subsite_id: { type: 'integer' },
          subsite_article_id: { type: 'integer' },
          status: { type: 'string' },
          custom_title: { type: 'string' },
          custom_excerpt: { type: 'string' },
          custom_keywords: { type: 'string' },
          custom_meta_description: { type: 'string' },
          intro_title: { type: 'string' },
          custom_seo_title: { type: 'string' },
          custom_seo_description: { type: 'string' },
          limit: { type: 'integer' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '分站内容管理', summary: `分站内容：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_subsite_contents', String(args.action ?? 'list_articles'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_distribution',
      description: '（仅超管）管理外部分发渠道与分发队列：列表、详情、健康探活、启停渠道、分发记录列表与失败重试。',
      riskTier: (args) => (['list_channels', 'channel_detail', 'health_check', 'list_distributions'].includes(String(args.action ?? '')) ? 'T0' : 'T2'),
      parameters: {
        type: 'object',
        properties: {
          action: {
            type: 'string',
            enum: ['list_channels', 'channel_detail', 'health_check', 'toggle_channel_status', 'list_distributions', 'retry_distribution'],
          },
          channel_id: { type: 'integer' },
          distribution_id: { type: 'integer' },
          status: { type: 'string' },
          limit: { type: 'integer' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '外部分发渠道', summary: `分发管理：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_distribution', String(args.action ?? 'list_channels'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_subsites_hosted',
      description: '查询行政区划（全员可用），以及管理城市分站矩阵与多域名托管站点（仅超管）。',
      riskTier: (args) =>
        ['list_regions', 'list_subsites', 'check_wildcard_dns', 'list_hosted_sites'].includes(String(args.action ?? '')) ? 'T0' : 'T2',
      parameters: {
        type: 'object',
        properties: {
          action: {
            type: 'string',
            enum: ['list_regions', 'list_subsites', 'batch_subsites', 'check_wildcard_dns', 'list_hosted_sites', 'hosted_site_status'],
          },
          keyword: { type: 'string' },
          level: { type: 'integer' },
          status: { type: 'string' },
          subsite_ids: { type: 'array', items: { type: 'integer' } },
          batch_action: { type: 'string' },
          sample_slug: { type: 'string' },
          channel_id: { type: 'integer' },
          limit: { type: 'integer' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '分站与托管站', summary: `分站/托管站：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_subsites_hosted', String(args.action ?? 'list_regions'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_manual_pub',
      description: '管理人工辅助发布工单：工单列表、创建工单（超管）、执行工单状态流转。',
      riskTier: (args) => (String(args.action ?? 'list') === 'list' ? 'T0' : 'T2'),
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['list', 'create', 'transition'] },
          manual_publication_id: { type: 'integer' },
          status: { type: 'string' },
          limit: { type: 'integer' },
          data: { type: 'object' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '人工发布工作台', summary: `人工发布：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_manual_pub', String(args.action ?? 'list'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_link_pool',
      description: '查询智能内链池总览、设置与目标 URL 列表。',
      riskTier: 'T0',
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['overview', 'list_targets'] },
          site_key: { type: 'string' },
          limit: { type: 'integer' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '智能内链池', summary: `内链池：${String(args.action ?? '')}`, kind: 'read' }),
      execute: (args, execCtx) => invokeCapability('geoflow_link_pool', String(args.action ?? 'overview'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_leads',
      description: '管理线索表单与线索跟进：表单列表/启停、线索列表（默认脱敏手机号邮箱）、更新跟进状态与备注、生成签名 CSV 导出下载卡。',
      riskTier: (args) => (['list_forms', 'list_leads', 'export_leads_csv'].includes(String(args.action ?? '')) ? 'T0' : 'T2'),
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['list_forms', 'toggle_form', 'list_leads', 'update_lead_status', 'export_leads_csv'] },
          form_id: { type: 'integer' },
          lead_id: { type: 'integer' },
          status: { type: 'string' },
          note: { type: 'string' },
          unmask: { type: 'boolean' },
          limit: { type: 'integer' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '线索与表单', summary: `线索管理：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_leads', String(args.action ?? 'list_leads'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_site_themes',
      description: '读取与更新站点基础品牌/SEO 设置，读取站点外观与主题配置。',
      riskTier: (args) => (['get_settings', 'get_appearance'].includes(String(args.action ?? '')) ? 'T0' : 'T2'),
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['get_settings', 'update_basic_settings', 'get_appearance'] },
          settings: { type: 'object' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: '站点与主题设置', summary: `站点设置：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_site_themes', String(args.action ?? 'get_settings'), args, execCtx),
    })

    // --- Phase 4: URL Governance, AI/Security/Account/Updater Ops & T3 Zero-LLM Protected Card ---
    tools.register({
      name: 'geoflow_url_governance',
      description: '（仅超管）查询支持 URL/固定链接变更治理的站点列表。',
      riskTier: 'T0',
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['list_sites'] },
          operation: { type: 'string' },
          target_id: { type: 'integer' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: 'URL 变更治理', summary: `URL 治理：${String(args.action ?? '')}`, kind: 'read' }),
      execute: (args, execCtx) => invokeCapability('geoflow_url_governance', String(args.action ?? 'list_sites'), args, execCtx),
    })

    tools.register({
      name: 'geoflow_ai_governance_ops',
      description: 'AI 配置（模型/提示词列表）、敏感词管理、管理员与 API Token 查询/吊销、审计日志检索、系统更新可用性检查与白名单安全自愈。',
      riskTier: (args) =>
        ['list_ai_models', 'list_prompts', 'list_sensitive_words', 'list_admins', 'list_api_tokens', 'list_activity_logs', 'updater_availability'].includes(
          String(args.action ?? ''),
        )
          ? 'T0'
          : 'T2',
      parameters: {
        type: 'object',
        properties: {
          action: {
            type: 'string',
            enum: [
              'list_ai_models',
              'list_prompts',
              'list_sensitive_words',
              'upsert_sensitive_word',
              'list_admins',
              'list_api_tokens',
              'revoke_api_token',
              'list_activity_logs',
              'updater_availability',
              'safe_self_heal',
            ],
          },
          type: { type: 'string' },
          category: { type: 'string' },
          word: { type: 'string' },
          severity: { type: 'string', enum: ['warning', 'block'] },
          is_enabled: { type: 'boolean' },
          suggestion: { type: 'string' },
          token_id: { type: 'integer' },
          action_filter: { type: 'string' },
          command: { type: 'string', enum: ['prune_ai_workspace', 'clear_view_cache', 'clear_route_cache'] },
          limit: { type: 'integer' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({ label: 'AI 配置与安全运维', summary: `治理运维：${String(args.action ?? '')}`, kind: 'write' }),
      execute: (args, execCtx) => invokeCapability('geoflow_ai_governance_ops', String(args.action ?? 'list_ai_models'), args, execCtx),
    })

    tools.register({
      name: 'request_protected_action',
      description:
        '发起 T3 零入模受保护安全验证卡（用于创建 API Token、内链池全局紧急熔断、修改统计代码、修改管理员密码）。密码与一次性密钥由浏览器直传 Laravel，严禁向模型询问密码。',
      riskTier: 'T0',
      parameters: {
        type: 'object',
        properties: {
          protected_action: {
            type: 'string',
            enum: ['create_api_token', 'toggle_link_pool_emergency_disable', 'update_protected_site_setting', 'change_admin_password'],
          },
          title: { type: 'string' },
          summary: { type: 'string' },
          arguments: { type: 'object' },
        },
        required: ['protected_action', 'title'],
      },
      presentCall: (args) => ({
        label: 'T3 受保护安全验证',
        summary: String(args.title ?? '等待管理员输入密码验证'),
        kind: 'interaction',
      }),
      presentResult: (_args, result) => ({
        label: 'T3 安全验证结果',
        summary: result.ok ? '已完成安全验证并执行（凭据已脱敏）' : `未执行：${result.error ?? ''}`,
        kind: 'interaction',
      }),
      execute: async (args, execCtx) => {
        const protectedAction = String(args.protected_action ?? '')
        const decision = await execCtx.requestInteraction({
          kind: 'protected_action',
          title: String(args.title ?? '受保护安全验证'),
          summary: String(args.summary ?? '请输入当前管理员密码直传服务端完成验证，凭据不会进入 AI 对话。'),
          toolName: 'request_protected_action',
          actionName: protectedAction,
          payload: {
            protected_action: protectedAction,
            arguments: args.arguments && typeof args.arguments === 'object' ? args.arguments : {},
            requires_confirmation: protectedAction === 'update_protected_site_setting',
            requires_new_password: protectedAction === 'change_admin_password',
          },
        })
        if (decision.decision !== 'approved') {
          return { ok: false, data: null, error: '管理员取消了该受保护安全操作。' }
        }
        return { ok: true, data: decision.payload }
      },
    })
  },
}
