import type { HarnessContext, HarnessPlugin } from '../core/context.ts'
import type { LlmService, LlmStreamRequest, StreamChunk } from '../core/types.ts'
import type { LaravelInternalClient } from './laravel-client.ts'

interface RawBridgeChunk {
  type?: string
  text?: string
  delta?: string
  id?: string
  callId?: string
  name?: string
  arguments?: Record<string, unknown> | string
  argumentsDelta?: string
  reason?: string
  provider?: string
  model?: string
  model_id?: number
  model_name?: string
  model_record_id?: number
  inputTokens?: number
  outputTokens?: number
  cacheReadTokens?: number
  usage?: { input_tokens?: number; output_tokens?: number; total_tokens?: number }
  error?: { code: string; message: string }
}

function safeParseArgs(raw: string): Record<string, unknown> {
  const trimmed = raw.trim()
  if (!trimmed) {
    return {}
  }
  try {
    const parsed = JSON.parse(trimmed)
    return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? (parsed as Record<string, unknown>) : {}
  } catch {
    return {}
  }
}

export function normalizeFinishReason(reason: string | undefined): 'stop' | 'tool_calls' | 'length' | 'error' {
  if (reason === 'tool_calls' || reason === 'tool-calls') {
    return 'tool_calls'
  }
  if (reason === 'length' || reason === 'max-tokens') {
    return 'length'
  }
  if (reason === 'error') {
    return 'error'
  }
  return 'stop'
}

export class LaravelLlmBridgeAdapter implements LlmService {
  private readonly client: LaravelInternalClient

  constructor(client: LaravelInternalClient) {
    this.client = client
  }

  async *stream(request: LlmStreamRequest, signal?: AbortSignal): AsyncGenerator<StreamChunk, void, unknown> {
    const pendingToolCalls = new Map<string, { name: string; argsBuffer: string }>()
    let modelMeta: { id?: number; name?: string; provider?: string } = {}
    let usage: { input_tokens?: number; output_tokens?: number; total_tokens?: number } | undefined

    for await (const raw of this.client.streamSse<RawBridgeChunk>(
      '/internal/ai-harness/llm/stream',
      {
        actor: request.actor,
        conversation_id: request.conversation_id,
        requested_model_id: request.requested_model_id ?? null,
        request_id: request.request_id,
        system: request.system,
        messages: request.messages,
        tools: request.tools,
        max_tokens: request.max_tokens,
        temperature: request.temperature,
      },
      signal,
    )) {
      const type = raw.type ?? ''

      if (type === 'meta') {
        modelMeta = {
          id: raw.model_record_id ?? raw.model_id,
          name: raw.model ?? raw.model_name,
          provider: raw.provider,
        }
        continue
      }

      if (type === 'text_delta' || type === 'text-delta') {
        const text = raw.text ?? raw.delta ?? ''
        if (text) {
          yield { type: 'text_delta', text }
        }
        continue
      }

      if (type === 'thinking_delta' || type === 'reasoning-delta') {
        const text = raw.text ?? raw.delta ?? ''
        if (text) {
          yield { type: 'thinking_delta', text }
        }
        continue
      }

      if (type === 'tool_call') {
        const args =
          typeof raw.arguments === 'string'
            ? safeParseArgs(raw.arguments)
            : raw.arguments && typeof raw.arguments === 'object'
              ? raw.arguments
              : {}
        yield {
          type: 'tool_call',
          id: String(raw.id ?? raw.callId ?? ''),
          name: String(raw.name ?? ''),
          arguments: args,
        }
        continue
      }

      if (type === 'tool-call-start') {
        const callId = String(raw.callId ?? raw.id ?? '')
        if (callId) {
          pendingToolCalls.set(callId, { name: String(raw.name ?? ''), argsBuffer: '' })
        }
        continue
      }

      if (type === 'tool-call-delta') {
        const callId = String(raw.callId ?? raw.id ?? '')
        const entry = pendingToolCalls.get(callId)
        if (entry && typeof raw.argumentsDelta === 'string') {
          entry.argsBuffer += raw.argumentsDelta
        }
        continue
      }

      if (type === 'tool-call-end') {
        const callId = String(raw.callId ?? raw.id ?? '')
        const entry = pendingToolCalls.get(callId)
        if (entry) {
          pendingToolCalls.delete(callId)
          yield {
            type: 'tool_call',
            id: callId,
            name: entry.name,
            arguments: safeParseArgs(entry.argsBuffer),
          }
        }
        continue
      }

      if (type === 'usage') {
        const inputTokens = Number(raw.inputTokens ?? 0)
        const outputTokens = Number(raw.outputTokens ?? 0)
        usage = {
          input_tokens: inputTokens,
          output_tokens: outputTokens,
          total_tokens: inputTokens + outputTokens,
        }
        continue
      }

      if (type === 'finish') {
        // Flush any unclosed tool calls defensively
        for (const [callId, entry] of pendingToolCalls.entries()) {
          yield {
            type: 'tool_call',
            id: callId,
            name: entry.name,
            arguments: safeParseArgs(entry.argsBuffer),
          }
        }
        pendingToolCalls.clear()

        yield {
          type: 'finish',
          reason: normalizeFinishReason(raw.reason),
          usage: raw.usage ?? usage,
          model_id: raw.model_id ?? modelMeta.id,
          model_name: raw.model_name ?? modelMeta.name,
          provider: raw.provider ?? modelMeta.provider,
          error: raw.error,
        }
      }
    }
  }
}

export const llmGeoflowPlugin: HarnessPlugin = {
  name: '@geoflow/dsh-llm-geoflow',
  apply(ctx: HarnessContext): void {
    const client = ctx.get<LaravelInternalClient>('laravelClient')
    ctx.provide<LlmService>('llm', new LaravelLlmBridgeAdapter(client))
  },
}
