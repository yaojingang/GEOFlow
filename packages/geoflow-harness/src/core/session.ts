import { randomUUID } from 'node:crypto'
import type { LlmMessage, LlmToolCall, PersistenceBackend, SessionEvent, SessionHeader, TodoItem } from './types.ts'

const COMPACTION_EVENT_THRESHOLD = 48
const COMPACTION_RECENT_WINDOW = 20

/**
 * Event-sourced DeepSeek Harness Session backed by PersistenceBackend.
 */
export class HarnessSession {
  readonly id: string
  meta: SessionHeader
  events: SessionEvent[]
  revision: string | null
  tainted = false
  todos: TodoItem[] = []
  private readonly pendingSteers: string[] = []
  private activeAbortController: AbortController | null = null

  constructor(id: string, meta: SessionHeader, events: SessionEvent[], revision: string | null) {
    this.id = id
    this.meta = meta
    this.events = events
    this.revision = revision
    this.hydrateTransientState()
  }

  private hydrateTransientState(): void {
    for (const event of this.events) {
      if (event.type === 'tool_result' && event.data?.untrusted_external === true) {
        this.tainted = true
      }
      if (event.type === 'todo_update' && Array.isArray(event.data?.items)) {
        this.todos = event.data.items as TodoItem[]
      }
    }
  }

  nextSeq(): number {
    if (this.events.length === 0) {
      return this.meta.last_seq >= 0 ? this.meta.last_seq + 1 : 0
    }
    return this.events[this.events.length - 1].seq + 1
  }

  beginTurn(): AbortSignal {
    this.cancelTurn()
    this.activeAbortController = new AbortController()
    return this.activeAbortController.signal
  }

  endTurn(): void {
    this.activeAbortController = null
  }

  cancelTurn(): boolean {
    if (!this.activeAbortController) {
      return false
    }
    this.activeAbortController.abort(new Error('Cancelled by administrator'))
    this.activeAbortController = null
    return true
  }

  enqueueSteer(message: string): void {
    const trimmed = message.trim()
    if (trimmed) {
      this.pendingSteers.push(trimmed)
    }
  }

  drainSteers(): string[] {
    return this.pendingSteers.splice(0)
  }

  /**
   * Project persisted SessionEvents into LLM messages, preserving reasoning_content
   * and tool_calls on assistant turns for KV-cache prefix stability.
   */
  toLlmMessages(): LlmMessage[] {
    let startIdx = 0
    for (let i = this.events.length - 1; i >= 0; i -= 1) {
      if (this.events[i].type === 'compaction_summary') {
        startIdx = i
        break
      }
    }

    const messages: LlmMessage[] = []
    for (let i = startIdx; i < this.events.length; i += 1) {
      const event = this.events[i]
      if (event.type === 'compaction_summary') {
        const summary = String(event.data.summary ?? '').trim()
        if (summary) {
          messages.push({
            role: 'user',
            content: `[历史对话压缩摘要]\n${summary}`,
          })
        }
        continue
      }

      if (event.type === 'user_message') {
        const text = String(event.data.content ?? '')
        if (text !== '') {
          messages.push({ role: 'user', content: text })
        }
        continue
      }

      if (event.type === 'assistant_message') {
        const content = String(event.data.content ?? '')
        const reasoning = typeof event.data.reasoning_content === 'string' ? event.data.reasoning_content : undefined
        const toolCalls = Array.isArray(event.data.tool_calls) ? (event.data.tool_calls as LlmToolCall[]) : undefined
        const msg: LlmMessage = { role: 'assistant', content }
        if (reasoning) {
          msg.reasoning_content = reasoning
        }
        if (toolCalls && toolCalls.length > 0) {
          msg.tool_calls = toolCalls
        }
        messages.push(msg)
        continue
      }

      if (event.type === 'tool_result') {
        const callId = String(event.data.call_id ?? '')
        const toolName = String(event.data.tool ?? '')
        const content = String(event.data.content ?? '')
        if (callId) {
          messages.push({
            role: 'tool',
            tool_call_id: callId,
            tool_name: toolName,
            content,
          })
        }
      }
    }

    return messages
  }
}

export class SessionManager {
  readonly bootId = randomUUID()
  private readonly cache = new Map<string, HarnessSession>()
  private readonly backend: PersistenceBackend

  constructor(backend: PersistenceBackend) {
    this.backend = backend
  }

  async open(conversationId: string, adminId?: number | null, activeProjectId?: number | null): Promise<HarnessSession> {
    const cached = this.cache.get(conversationId)
    if (cached) {
      const remoteRevision = await this.backend.readStoredRevision(conversationId)
      if (remoteRevision === cached.revision) {
        if (activeProjectId !== undefined) {
          cached.meta.active_project_id = activeProjectId
        }
        return cached
      }
    }

    const stored = await this.backend.loadStored(conversationId)
    if (stored) {
      const session = new HarnessSession(conversationId, stored.meta, stored.events, stored.revision)
      if (activeProjectId !== undefined) {
        session.meta.active_project_id = activeProjectId
      }
      this.cache.set(conversationId, session)
      return session
    }

    const freshMeta: SessionHeader = {
      id: conversationId,
      admin_id: adminId ?? null,
      active_project_id: activeProjectId ?? null,
      title: null,
      last_seq: -1,
      revision: 0,
      harness_boot_id: this.bootId,
    }
    const session = new HarnessSession(conversationId, freshMeta, [], null)
    this.cache.set(conversationId, session)
    return session
  }

  getCached(conversationId: string): HarnessSession | undefined {
    return this.cache.get(conversationId)
  }

  async appendEvents(
    session: HarnessSession,
    newEvents: Array<Omit<SessionEvent, 'seq' | 'ts'>>,
    adminId?: number | null,
  ): Promise<SessionEvent[]> {
    if (newEvents.length === 0) {
      return []
    }

    let seq = session.nextSeq()
    const stamped: SessionEvent[] = newEvents.map((ev) => ({
      seq: seq++,
      type: ev.type,
      ts: new Date().toISOString(),
      data: ev.data,
    }))

    const result = await this.backend.appendBatch(
      session.id,
      {
        title: session.meta.title,
        active_project_id: session.meta.active_project_id,
      },
      stamped,
      adminId ?? session.meta.admin_id ?? null,
      this.bootId,
    )

    session.events.push(...stamped)
    session.meta.last_seq = result.last_seq
    session.revision = result.revision
    return stamped
  }

  /**
   * Compact older events into a deterministic compaction_summary marker when
   * event count grows large, keeping the recent window lossless.
   */
  async maybeCompact(session: HarnessSession, adminId?: number | null, force = false): Promise<boolean> {
    let lastCompactionIdx = -1
    for (let i = session.events.length - 1; i >= 0; i -= 1) {
      if (session.events[i].type === 'compaction_summary') {
        lastCompactionIdx = i
        break
      }
    }

    const activeSpan = session.events.length - (lastCompactionIdx + 1)
    if (!force && activeSpan < COMPACTION_EVENT_THRESHOLD) {
      return false
    }

    const sliceEnd = force
      ? session.events.length
      : Math.max(lastCompactionIdx + 1, session.events.length - COMPACTION_RECENT_WINDOW)
    const older = session.events.slice(lastCompactionIdx + 1, sliceEnd)
    const lines: string[] = []
    for (const ev of older) {
      if (ev.type === 'user_message') {
        lines.push(`- 管理员提问: ${String(ev.data.content ?? '').slice(0, 140)}`)
      } else if (ev.type === 'assistant_message' && ev.data.content) {
        lines.push(`- 管家回复: ${String(ev.data.content ?? '').slice(0, 160)}`)
      } else if (ev.type === 'tool_result') {
        lines.push(`- 工具(${String(ev.data.tool ?? '')}): ${ev.data.ok ? '成功' : '失败'}`)
      }
    }

    if (lines.length === 0) {
      return false
    }

    await this.appendEvents(
      session,
      [
        {
          type: 'compaction_summary',
          data: {
            compacted_count: older.length,
            summary: lines.slice(-24).join('\n'),
          },
        },
      ],
      adminId,
    )
    return true
  }
}
