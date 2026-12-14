export type RiskTier = 'T0' | 'T1' | 'T2' | 'T3' | 'T4'

export interface ActorIdentity {
  admin_id: number
  auth_version: number
  role: 'super_admin' | 'admin' | 'staff' | 'client' | string
  username?: string
  display_name?: string
  active_project_id?: number | null
  permissions?: string[]
}

export interface SessionHeader {
  id: string
  admin_id?: number | null
  active_project_id?: number | null
  title?: string | null
  last_seq: number
  revision: number
  harness_boot_id?: string | null
  updated_at?: string | null
  created_at?: string | null
}

export interface SessionEvent {
  seq: number
  type:
    | 'user_message'
    | 'assistant_message'
    | 'tool_call'
    | 'tool_result'
    | 'todo_update'
    | 'compaction_summary'
    | 'system_note'
  ts: string
  data: Record<string, unknown>
}

export interface StoredSession {
  meta: SessionHeader
  events: SessionEvent[]
  revision: string
}

export interface PersistenceBackend {
  loadStored(conversationId: string): Promise<StoredSession | null>
  loadStoredFrom(conversationId: string, fromSeq: number): Promise<StoredSession | null>
  readStoredRevision(conversationId: string): Promise<string | null>
  appendBatch(
    conversationId: string,
    meta: Partial<SessionHeader>,
    events: SessionEvent[],
    adminId?: number | null,
    harnessBootId?: string | null,
  ): Promise<{ revision: string; last_seq: number }>
  commitRepair(
    conversationId: string,
    meta: Partial<SessionHeader>,
    tornFromSeq: number | null,
    closers: SessionEvent[],
    adminId?: number | null,
    harnessBootId?: string | null,
  ): Promise<{ revision: string; last_seq: number }>
  listHeaders(adminId?: number | null, limit?: number): Promise<SessionHeader[]>
}

export interface LlmToolCall {
  id: string
  name: string
  arguments: Record<string, unknown>
}

export interface LlmMessage {
  role: 'user' | 'assistant' | 'tool'
  content: string
  reasoning_content?: string
  tool_calls?: LlmToolCall[]
  tool_call_id?: string
  tool_name?: string
}

export interface ToolSchema {
  name: string
  description: string
  parameters: Record<string, unknown>
}

export type StreamChunk =
  | { type: 'text_delta'; text: string }
  | { type: 'thinking_delta'; text: string }
  | { type: 'tool_call'; id: string; name: string; arguments: Record<string, unknown> }
  | {
      type: 'finish'
      reason: 'stop' | 'tool_calls' | 'length' | 'error'
      usage?: { input_tokens?: number; output_tokens?: number; total_tokens?: number }
      model_id?: number
      model_name?: string
      provider?: string
      error?: { code: string; message: string }
    }

export interface LlmStreamRequest {
  actor: ActorIdentity
  conversation_id: string
  requested_model_id?: number | null
  request_id?: string
  system: string
  messages: LlmMessage[]
  tools: ToolSchema[]
  max_tokens?: number
  temperature?: number
}

export interface LlmService {
  stream(request: LlmStreamRequest, signal?: AbortSignal): AsyncGenerator<StreamChunk, void, unknown>
}

export interface TodoItem {
  id: string
  content: string
  status: 'pending' | 'in_progress' | 'completed' | 'cancelled'
}

export interface ChartSeries {
  name: string
  values: number[]
}

export interface ChartSpec {
  type: 'bar' | 'line' | 'pie' | 'table'
  title: string
  subtitle?: string
  labels?: string[]
  series?: ChartSeries[]
  columns?: string[]
  rows?: Array<Array<string | number | null>>
}

export interface InteractionPayload {
  id: string
  kind: 'question' | 'plan_review' | 'approval' | 'protected_action'
  title: string
  summary?: string
  tool_name?: string
  action_name?: string
  payload: Record<string, unknown>
  expires_at?: string
}

export interface InteractionDecision {
  decision: 'approved' | 'rejected' | 'answered'
  payload: Record<string, unknown>
}

export interface RequestInteractionInput {
  kind: 'question' | 'plan_review' | 'approval' | 'protected_action'
  title: string
  summary?: string
  toolName?: string
  actionName?: string
  payload: Record<string, unknown>
  targetDigest?: string
}

export interface ToolPresentation {
  label: string
  summary: string
  kind?: 'read' | 'analytics' | 'sandbox' | 'todo' | 'write' | 'interaction'
}

export interface ToolExecutionContext {
  conversationId: string
  actor: ActorIdentity
  signal: AbortSignal
  emit: (event: ButlerSseEvent) => void
  isSessionTainted: () => boolean
  markSessionTainted: () => void
  setTodos: (todos: TodoItem[]) => void
  requestInteraction: (input: RequestInteractionInput) => Promise<InteractionDecision>
}

export interface ToolExecutionResult {
  ok: boolean
  data: unknown
  untrustedExternal?: boolean
  relatedFeatures?: Array<Record<string, unknown>>
  charts?: ChartSpec[]
  downloadCards?: Array<Record<string, unknown>>
  jobProgress?: Array<Record<string, unknown>>
  error?: string
}

export interface ToolDefinition {
  name: string
  description: string
  parameters: Record<string, unknown>
  requiredPermission?: string
  riskTier?: RiskTier | ((args: Record<string, unknown>) => RiskTier)
  presentCall?: (args: Record<string, unknown>) => ToolPresentation
  presentResult?: (args: Record<string, unknown>, result: ToolExecutionResult) => ToolPresentation
  execute: (args: Record<string, unknown>, execCtx: ToolExecutionContext) => Promise<ToolExecutionResult>
}

export interface ToolRestriction {
  allowlist?: string[]
  denylist?: string[]
}

export type ToolGuard = (
  tool: ToolDefinition,
  args: Record<string, unknown>,
  execCtx: ToolExecutionContext,
) => Promise<{ allowed: true } | { allowed: false; reason: string }> | { allowed: true } | { allowed: false; reason: string }

export type ButlerSseEvent =
  | { type: 'reasoning'; delta: string }
  | { type: 'tool_call'; call_id: string; tool: string; label: string; summary: string; arguments: Record<string, unknown> }
  | {
      type: 'tool_result'
      call_id: string
      tool: string
      ok: boolean
      label: string
      summary: string
      untrusted_external?: boolean
    }
  | { type: 'todo'; items: TodoItem[] }
  | { type: 'chart'; chart: ChartSpec }
  | { type: 'interaction'; interaction: InteractionPayload }
  | { type: 'interaction_resolved'; interaction_id: string; decision: string }
  | { type: 'job_progress'; job: Record<string, unknown> }
  | { type: 'download_card'; card: Record<string, unknown> }
  | { type: 'delta'; delta: string }
  | { type: 'related_features'; features: Array<Record<string, unknown>> }
  | { type: 'title'; title: string }
  | {
      type: 'done'
      content: string
      reasoning?: string
      charts?: ChartSpec[]
      todos?: TodoItem[]
      download_cards?: Array<Record<string, unknown>>
      jobs?: Array<Record<string, unknown>>
      related_features?: Array<Record<string, unknown>>
      tool_calls?: Array<{ call_id: string; tool: string; label: string; summary: string; ok: boolean }>
      model?: { id?: number; name?: string; provider?: string }
      usage?: { input_tokens?: number; output_tokens?: number; total_tokens?: number }
    }
  | { type: 'error'; code: string; message: string }
