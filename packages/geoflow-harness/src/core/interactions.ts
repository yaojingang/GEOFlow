import type {
  ActorIdentity,
  ButlerSseEvent,
  InteractionDecision,
  InteractionPayload,
  RequestInteractionInput,
} from './types.ts'
import type { LaravelInternalClient } from '../plugins/laravel-client.ts'

interface PendingWaiter {
  resolve: (decision: InteractionDecision) => void
  reject: (error: Error) => void
}

/**
 * Coordinates human-in-the-loop interactions (ask_user_question, plan_review, T2 approval).
 * Persists pending cards to Laravel `ai_butler_interactions` so they survive container restarts,
 * while resolving in-memory Promises in milliseconds when the same Harness process is alive.
 */
export class InteractionCoordinator {
  private readonly pending = new Map<string, PendingWaiter>()
  private readonly client: LaravelInternalClient
  private readonly bootId: string

  constructor(client: LaravelInternalClient, bootId: string) {
    this.client = client
    this.bootId = bootId
  }

  async request(
    conversationId: string,
    actor: ActorIdentity,
    input: RequestInteractionInput,
    emit: (event: ButlerSseEvent) => void,
    signal: AbortSignal,
  ): Promise<InteractionDecision> {
    const persisted = await this.client.json<{ ok: boolean; interaction: InteractionPayload }>(
      'POST',
      '/internal/ai-harness/interactions',
      {
        actor,
        conversation_id: conversationId,
        harness_boot_id: this.bootId,
        kind: input.kind,
        title: input.title,
        summary: input.summary ?? null,
        tool_name: input.toolName ?? null,
        action_name: input.actionName ?? null,
        payload: input.payload,
        target_digest: input.targetDigest ?? null,
      },
      signal,
    )

    const interaction = persisted.interaction
    emit({ type: 'interaction', interaction })

    return new Promise<InteractionDecision>((resolve, reject) => {
      if (signal.aborted) {
        reject(new Error('交互请求已取消。'))
        return
      }

      const onAbort = (): void => {
        clearTimeout(expiryTimer)
        this.pending.delete(interaction.id)
        reject(new Error('交互请求已取消。'))
      }
      signal.addEventListener('abort', onAbort, { once: true })

      const expiryTimer = setTimeout(() => {
        if (this.pending.delete(interaction.id)) {
          signal.removeEventListener('abort', onAbort)
          reject(new Error('交互请求已超时过期。'))
        }
      }, 30 * 60 * 1000)

      this.pending.set(interaction.id, {
        resolve: (decision) => {
          clearTimeout(expiryTimer)
          signal.removeEventListener('abort', onAbort)
          emit({ type: 'interaction_resolved', interaction_id: interaction.id, decision: decision.decision })
          resolve(decision)
        },
        reject: (err) => {
          clearTimeout(expiryTimer)
          signal.removeEventListener('abort', onAbort)
          reject(err)
        },
      })
    })
  }

  resolve(interactionId: string, decision: InteractionDecision): boolean {
    const waiter = this.pending.get(interactionId)
    if (!waiter) {
      return false
    }
    this.pending.delete(interactionId)
    waiter.resolve(decision)
    return true
  }
}
