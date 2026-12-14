import type {
  ActorIdentity,
  ButlerSseEvent,
  ChartSpec,
  LlmMessage,
  LlmService,
  LlmToolCall,
  TodoItem,
  ToolRestriction,
} from './types.ts'
import { BUILTIN_GEO_SKILLS, findBuiltinSkill } from '../plugins/skills-geoflow.ts'
import type { InteractionCoordinator } from './interactions.ts'
import type { HarnessSession, SessionManager } from './session.ts'
import type { ToolRegistry } from './tools.ts'

export interface PromptPolicy {
  buildSystemPrompt(actor: ActorIdentity, session: HarnessSession): string
  restrictionFor(actor: ActorIdentity): ToolRestriction
  formatToolResultForModel(toolName: string, data: unknown, untrustedExternal: boolean, error?: string): string
}

export interface RunTurnOptions {
  conversationId: string
  actor: ActorIdentity
  prompt: string
  requestedModelId?: number | null
  maxSteps?: number
  emit: (event: ButlerSseEvent) => void
}

const DEFAULT_MAX_STEPS = 8

export class AgentLoop {
  private readonly sessions: SessionManager
  private readonly llm: LlmService
  private readonly tools: ToolRegistry
  private readonly policy: PromptPolicy
  private readonly interactions?: InteractionCoordinator

  constructor(
    sessions: SessionManager,
    llm: LlmService,
    tools: ToolRegistry,
    policy: PromptPolicy,
    interactions?: InteractionCoordinator,
  ) {
    this.sessions = sessions
    this.llm = llm
    this.tools = tools
    this.policy = policy
    this.interactions = interactions
  }

  async runTurn(options: RunTurnOptions): Promise<void> {
    const { conversationId, actor, prompt, requestedModelId, emit } = options
    const maxSteps = Math.max(1, Math.min(12, options.maxSteps ?? DEFAULT_MAX_STEPS))
    const session = await this.sessions.open(conversationId, actor.admin_id, actor.active_project_id)
    const signal = session.beginTurn()

    const charts: ChartSpec[] = []
    const downloadCards: Array<Record<string, unknown>> = []
    const jobs: Array<Record<string, unknown>> = []
    const relatedFeatures: Array<Record<string, unknown>> = []
    const toolTrace: Array<{ call_id: string; tool: string; label: string; summary: string; ok: boolean }> = []
    let finalContent = ''
    let accumulatedReasoning = ''
    let lastModel: { id?: number; name?: string; provider?: string } | undefined
    let lastUsage: { input_tokens?: number; output_tokens?: number; total_tokens?: number } | undefined

    try {
      // Slash command handling: /compact, /plan, /skill <name>
      const trimmedPrompt = prompt.trim()
      if (trimmedPrompt === '/compact') {
        const compacted = await this.sessions.maybeCompact(session, actor.admin_id, true)
        const reply = compacted ? '已完成当前会话历史上下文压缩，后续对话将基于压缩摘要继续。' : '当前会话上下文较短，无需压缩。'
        emit({ type: 'delta', delta: reply })
        emit({ type: 'done', content: reply })
        return
      }

      if (trimmedPrompt === '/skill' || trimmedPrompt === '/skill list') {
        const listText = [
          '可用的 GEOFlow 内置运营 SOP Skills（输入 `/skill <名称> <需求>` 即可调用）：',
          ...BUILTIN_GEO_SKILLS.map((s) => `- \`${s.name}\`：${s.title} — ${s.description}`),
        ].join('\n')
        emit({ type: 'delta', delta: listText })
        emit({ type: 'done', content: listText })
        return
      }

      let effectivePrompt = prompt
      if (trimmedPrompt.startsWith('/plan ')) {
        effectivePrompt = `[计划优先模式：请先只读调研并调用 submit_plan_review 提交执行方案审阅卡，未获批准前不要执行写操作]\n${trimmedPrompt.slice(6).trim()}`
      } else if (trimmedPrompt.startsWith('/skill ')) {
        const rest = trimmedPrompt.slice(7).trim()
        const [skillName, ...tail] = rest.split(/\s+/)
        const skill = findBuiltinSkill(skillName ?? '')
        if (!skill) {
          const reply = `未找到 Skill「${skillName ?? ''}」。可用：${BUILTIN_GEO_SKILLS.map((s) => `\`${s.name}\``).join('、')}。`
          emit({ type: 'delta', delta: reply })
          emit({ type: 'done', content: reply })
          return
        }
        effectivePrompt = `[已加载 SOP Skill: ${skill.name}]\n${skill.sop}\n\n管理员需求：${tail.join(' ') || skill.title}`
      }

      await this.sessions.appendEvents(
        session,
        [{ type: 'user_message', data: { content: effectivePrompt } }],
        actor.admin_id,
      )

      const restriction = this.policy.restrictionFor(actor)
      const toolSchemas = this.tools.schemasFor(restriction)

      for (let step = 0; step < maxSteps; step += 1) {
        if (signal.aborted) {
          emit({ type: 'error', code: 'CANCELLED', message: '任务已取消。' })
          return
        }

        const steers = session.drainSteers()
        if (steers.length > 0) {
          await this.sessions.appendEvents(
            session,
            steers.map((text) => ({ type: 'user_message' as const, data: { content: `[中途补充指示] ${text}` } })),
            actor.admin_id,
          )
        }

        const messages: LlmMessage[] = session.toLlmMessages()
        const system = this.policy.buildSystemPrompt(actor, session)

        let stepText = ''
        let stepReasoning = ''
        const stepToolCalls: LlmToolCall[] = []
        let finishReason: 'stop' | 'tool_calls' | 'length' | 'error' = 'stop'
        let finishError: { code: string; message: string } | undefined

        for await (const chunk of this.llm.stream(
          {
            actor,
            conversation_id: conversationId,
            requested_model_id: requestedModelId ?? null,
            request_id: `butler:${conversationId}:step${step + 1}`,
            system,
            messages,
            tools: toolSchemas,
          },
          signal,
        )) {
          if (signal.aborted) {
            emit({ type: 'error', code: 'CANCELLED', message: '任务已取消。' })
            return
          }

          if (chunk.type === 'thinking_delta') {
            stepReasoning += chunk.text
            accumulatedReasoning += chunk.text
            emit({ type: 'reasoning', delta: chunk.text })
          } else if (chunk.type === 'text_delta') {
            stepText += chunk.text
            emit({ type: 'delta', delta: chunk.text })
          } else if (chunk.type === 'tool_call') {
            stepToolCalls.push({
              id: chunk.id,
              name: chunk.name,
              arguments: chunk.arguments,
            })
          } else if (chunk.type === 'finish') {
            finishReason = chunk.reason
            finishError = chunk.error
            if (chunk.usage) {
              lastUsage = chunk.usage
            }
            if (chunk.model_id || chunk.model_name || chunk.provider) {
              lastModel = { id: chunk.model_id, name: chunk.model_name, provider: chunk.provider }
            }
          }
        }

        if (finishReason === 'error') {
          emit({
            type: 'error',
            code: finishError?.code ?? 'LLM_ERROR',
            message: finishError?.message ?? '模型调用失败，请稍后重试。',
          })
          return
        }

        await this.sessions.appendEvents(
          session,
          [
            {
              type: 'assistant_message',
              data: {
                content: stepText,
                reasoning_content: stepReasoning || undefined,
                tool_calls: stepToolCalls.length > 0 ? stepToolCalls : undefined,
              },
            },
          ],
          actor.admin_id,
        )

        if (stepToolCalls.length === 0) {
          finalContent = stepText
          break
        }

        // Execute each tool call and append tool_result events
        const toolResultEvents: Array<{ type: 'tool_result'; data: Record<string, unknown> }> = []
        for (const call of stepToolCalls) {
          if (signal.aborted) {
            emit({ type: 'error', code: 'CANCELLED', message: '任务已取消。' })
            return
          }

          const registeredTool = this.tools.get(call.name)
          const previewCall = registeredTool
            ? this.tools.presentCall(registeredTool, call.arguments)
            : { label: call.name, summary: `调用 ${call.name}` }

          emit({
            type: 'tool_call',
            call_id: call.id,
            tool: call.name,
            label: previewCall.label,
            summary: previewCall.summary,
            arguments: call.arguments,
          })

          const execOutcome = await this.tools.execute(
            call.name,
            call.arguments,
            {
              conversationId,
              actor,
              signal,
              emit,
              isSessionTainted: () => session.tainted,
              markSessionTainted: () => {
                session.tainted = true
              },
              setTodos: (items: TodoItem[]) => {
                session.todos = items
                emit({ type: 'todo', items })
              },
              requestInteraction: async (input) => {
                if (!this.interactions) {
                  return { decision: 'rejected', payload: { reason: 'Interaction coordinator unavailable' } }
                }
                return this.interactions.request(conversationId, actor, input, emit, signal)
              },
            },
            restriction,
          )

          const { result, resultView } = execOutcome
          if (result.untrustedExternal) {
            session.tainted = true
          }

          if (Array.isArray(result.charts) && result.charts.length > 0) {
            for (const chart of result.charts) {
              charts.push(chart)
              emit({ type: 'chart', chart })
            }
          }

          if (Array.isArray(result.downloadCards) && result.downloadCards.length > 0) {
            for (const card of result.downloadCards) {
              downloadCards.push(card)
              emit({ type: 'download_card', card })
            }
          }

          if (Array.isArray(result.jobProgress) && result.jobProgress.length > 0) {
            for (const job of result.jobProgress) {
              jobs.push(job)
              emit({ type: 'job_progress', job })
            }
          }

          if (Array.isArray(result.relatedFeatures) && result.relatedFeatures.length > 0) {
            for (const feature of result.relatedFeatures) {
              relatedFeatures.push(feature)
            }
            emit({ type: 'related_features', features: result.relatedFeatures })
          }

          toolTrace.push({
            call_id: call.id,
            tool: call.name,
            label: resultView.label,
            summary: resultView.summary,
            ok: result.ok,
          })

          emit({
            type: 'tool_result',
            call_id: call.id,
            tool: call.name,
            ok: result.ok,
            label: resultView.label,
            summary: resultView.summary,
            untrusted_external: result.untrustedExternal,
          })

          const formatted = this.policy.formatToolResultForModel(
            call.name,
            result.data,
            Boolean(result.untrustedExternal),
            result.error,
          )

          toolResultEvents.push({
            type: 'tool_result',
            data: {
              call_id: call.id,
              tool: call.name,
              ok: result.ok,
              untrusted_external: Boolean(result.untrustedExternal),
              content: formatted,
            },
          })
        }

        await this.sessions.appendEvents(session, toolResultEvents, actor.admin_id)
      }

      if (!session.meta.title && prompt.trim()) {
        const autoTitle = prompt.trim().replace(/\s+/g, ' ').slice(0, 32)
        session.meta.title = autoTitle
        emit({ type: 'title', title: autoTitle })
      }

      await this.sessions.maybeCompact(session, actor.admin_id)

      emit({
        type: 'done',
        content: finalContent,
        reasoning: accumulatedReasoning || undefined,
        charts: charts.length > 0 ? charts : undefined,
        todos: session.todos.length > 0 ? session.todos : undefined,
        download_cards: downloadCards.length > 0 ? downloadCards : undefined,
        jobs: jobs.length > 0 ? jobs : undefined,
        related_features: relatedFeatures.length > 0 ? relatedFeatures : undefined,
        tool_calls: toolTrace.length > 0 ? toolTrace : undefined,
        model: lastModel,
        usage: lastUsage,
      })
    } finally {
      session.endTurn()
    }
  }
}
