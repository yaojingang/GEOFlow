import type { PromptPolicy } from '../core/agent-loop.ts'
import type { HarnessContext, HarnessPlugin } from '../core/context.ts'
import type { ToolRegistry } from '../core/tools.ts'
import type { ChartSpec, LlmMessage, LlmService, LlmToolCall, ToolRestriction } from '../core/types.ts'

export interface SubagentProfile {
  name: 'geo-analyst' | 'content-architect' | 'site-distribution-ops' | 'system-governor'
  title: string
  systemPrompt: string
  allowlist: string[]
}

export const SUBAGENT_PROFILES: ReadonlyArray<SubagentProfile> = [
  {
    name: 'geo-analyst',
    title: '只读数据分析师',
    systemPrompt:
      '你是 GEOFlow 专职只读数据分析师（geo-analyst）。仅可调用只读分析与沙箱工具，禁止任何写操作。请基于真实数据输出结构化归因结论与关键指标摘要。',
    allowlist: [
      'geoflow_context_help',
      'geoflow_dashboard_analytics',
      'geoflow_ai_visibility',
      'geoflow_data_sandbox',
    ],
  },
  {
    name: 'content-architect',
    title: '内容与知识架构师',
    systemPrompt:
      '你是 GEOFlow 专职内容与知识架构师（content-architect），负责项目、任务、文章、AI 质检优化、专题、素材库与知识库盘点与编排。',
    allowlist: [
      'geoflow_context_help',
      'geoflow_projects',
      'geoflow_tasks',
      'geoflow_articles',
      'geoflow_article_quality',
      'geoflow_topics',
      'geoflow_materials',
      'geoflow_knowledge',
      'geoflow_data_sandbox',
    ],
  },
  {
    name: 'site-distribution-ops',
    title: '多站与增长运营官',
    systemPrompt:
      '你是 GEOFlow 专职多站与增长运营官（site-distribution-ops），负责外部分发、城市分站、托管站、人工发布、内链池、线索与站点外观巡检与编排。',
    allowlist: [
      'geoflow_context_help',
      'geoflow_subsite_contents',
      'geoflow_distribution',
      'geoflow_subsites_hosted',
      'geoflow_manual_pub',
      'geoflow_link_pool',
      'geoflow_leads',
      'geoflow_site_themes',
      'geoflow_data_sandbox',
    ],
  },
  {
    name: 'system-governor',
    title: '系统配置与安全管家',
    systemPrompt:
      '你是 GEOFlow 专职系统配置与安全管家（system-governor），负责 AI 配置、敏感词风控、账号与 Token、审计日志、URL 治理与系统健康巡检。高危敏感操作必须走 T3 安全验证卡。',
    allowlist: [
      'geoflow_context_help',
      'geoflow_projects',
      'geoflow_url_governance',
      'geoflow_ai_governance_ops',
      'request_protected_action',
    ],
  },
]

export function intersectRestrictions(parent: ToolRestriction, childAllowlist: string[]): ToolRestriction {
  const parentAllow = parent.allowlist ? new Set(parent.allowlist) : null
  const parentDeny = new Set(parent.denylist ?? [])
  // Subagents can NEVER recursively delegate to another subagent
  parentDeny.add('delegate_subagent')

  const allowed = childAllowlist.filter((name) => {
    if (parentDeny.has(name)) {
      return false
    }
    if (parentAllow && !parentAllow.has(name)) {
      return false
    }
    return true
  })

  return {
    allowlist: allowed,
    denylist: [...parentDeny],
  }
}

export const subagentsGeoflowPlugin: HarnessPlugin = {
  name: '@geoflow/dsh-subagents-geoflow',
  apply(ctx: HarnessContext): void {
    const tools = ctx.get<ToolRegistry>('tools')
    const llm = ctx.get<LlmService>('llm')
    const policy = ctx.get<PromptPolicy>('policy')

    tools.register({
      name: 'delegate_subagent',
      description:
        '将专项调研、数据分析或模块盘点委派给角色隔离的内存子代理（geo-analyst / content-architect / site-distribution-ops / system-governor）。子代理严格继承当前管理员权限交集，无法越权或递归委派。',
      riskTier: 'T0',
      parameters: {
        type: 'object',
        properties: {
          subagent: {
            type: 'string',
            enum: ['geo-analyst', 'content-architect', 'site-distribution-ops', 'system-governor'],
          },
          task: { type: 'string', description: '交给子代理的具体任务描述与期望返回格式' },
        },
        required: ['subagent', 'task'],
      },
      presentCall: (args) => {
        const profile = SUBAGENT_PROFILES.find((p) => p.name === args.subagent)
        return {
          label: `子代理 · ${profile?.title ?? String(args.subagent ?? '')}`,
          summary: String(args.task ?? '').slice(0, 60) || '委派专项子代理执行',
          kind: 'analytics',
        }
      },
      presentResult: (args, result) => {
        const profile = SUBAGENT_PROFILES.find((p) => p.name === args.subagent)
        return {
          label: `子代理 · ${profile?.title ?? String(args.subagent ?? '')}`,
          summary: result.ok ? '子代理已完成分析并汇总报告' : `子代理执行失败：${result.error ?? ''}`,
          kind: 'analytics',
        }
      },
      execute: async (args, execCtx) => {
        const profile = SUBAGENT_PROFILES.find((p) => p.name === args.subagent)
        const task = String(args.task ?? '').trim()
        if (!profile || !task) {
          return { ok: false, data: null, error: '无效的子代理名称或任务为空。' }
        }

        const parentRestriction = policy.restrictionFor(execCtx.actor)
        const subRestriction = intersectRestrictions(parentRestriction, profile.allowlist)
        const subSchemas = tools.schemasFor(subRestriction)

        const messages: LlmMessage[] = [{ role: 'user', content: task }]
        let finalText = ''
        let subTainted = execCtx.isSessionTainted()
        const collectedCharts: ChartSpec[] = []
        const collectedDownloads: Array<Record<string, unknown>> = []
        const collectedJobs: Array<Record<string, unknown>> = []
        const collectedFeatures: Array<Record<string, unknown>> = []
        const maxSubSteps = 4

        for (let step = 0; step < maxSubSteps; step += 1) {
          if (execCtx.signal.aborted) {
            return { ok: false, data: null, error: '子代理任务已取消。' }
          }

          let stepText = ''
          let stepReasoning = ''
          const stepCalls: LlmToolCall[] = []
          let errored: string | null = null

          for await (const chunk of llm.stream(
            {
              actor: execCtx.actor,
              conversation_id: execCtx.conversationId,
              request_id: `subagent:${profile.name}:${execCtx.conversationId}:s${step + 1}`,
              system: profile.systemPrompt,
              messages,
              tools: subSchemas,
            },
            execCtx.signal,
          )) {
            if (chunk.type === 'text_delta') stepText += chunk.text
            else if (chunk.type === 'thinking_delta') stepReasoning += chunk.text
            else if (chunk.type === 'tool_call') stepCalls.push({ id: chunk.id, name: chunk.name, arguments: chunk.arguments })
            else if (chunk.type === 'finish' && chunk.reason === 'error') {
              errored = chunk.error?.message ?? '子代理模型调用失败'
            }
          }

          if (errored) {
            return { ok: false, data: null, error: errored }
          }

          messages.push({
            role: 'assistant',
            content: stepText,
            reasoning_content: stepReasoning || undefined,
            tool_calls: stepCalls.length > 0 ? stepCalls : undefined,
          })

          if (stepCalls.length === 0) {
            finalText = stepText
            break
          }

          for (const call of stepCalls) {
            const { result } = await tools.execute(
              call.name,
              call.arguments,
              {
                ...execCtx,
                setTodos: () => {
                  // Parent orchestrator owns the user-facing todo checklist
                },
                isSessionTainted: () => subTainted,
                markSessionTainted: () => {
                  subTainted = true
                  execCtx.markSessionTainted()
                },
              },
              subRestriction,
            )
            if (result.untrustedExternal) {
              subTainted = true
              execCtx.markSessionTainted()
            }
            if (Array.isArray(result.charts)) collectedCharts.push(...result.charts)
            if (Array.isArray(result.downloadCards)) collectedDownloads.push(...result.downloadCards)
            if (Array.isArray(result.jobProgress)) collectedJobs.push(...result.jobProgress)
            if (Array.isArray(result.relatedFeatures)) collectedFeatures.push(...result.relatedFeatures)
            messages.push({
              role: 'tool',
              tool_call_id: call.id,
              tool_name: call.name,
              content: policy.formatToolResultForModel(call.name, result.data, Boolean(result.untrustedExternal), result.error),
            })
          }
        }

        return {
          ok: true,
          data: {
            subagent: profile.name,
            title: profile.title,
            allowed_tools: subRestriction.allowlist,
            report: finalText || '子代理已完成检查，未产生额外文本。',
          },
          untrustedExternal: subTainted,
          charts: collectedCharts.length > 0 ? collectedCharts : undefined,
          downloadCards: collectedDownloads.length > 0 ? collectedDownloads : undefined,
          jobProgress: collectedJobs.length > 0 ? collectedJobs : undefined,
          relatedFeatures: collectedFeatures.length > 0 ? collectedFeatures : undefined,
        }
      },
    })
  },
}
