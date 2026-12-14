import type { HarnessContext, HarnessPlugin } from '../core/context.ts'
import type { PersistenceBackend, SessionEvent, SessionHeader, StoredSession } from '../core/types.ts'
import type { LaravelInternalClient } from './laravel-client.ts'

export class LaravelPersistenceBackend implements PersistenceBackend {
  private readonly client: LaravelInternalClient

  constructor(client: LaravelInternalClient) {
    this.client = client
  }

  async loadStored(conversationId: string): Promise<StoredSession | null> {
    const res = await this.client.json<{ ok: boolean; found: boolean; session: StoredSession | null }>(
      'GET',
      `/internal/ai-harness/sessions/${encodeURIComponent(conversationId)}`,
    )
    return res.found ? res.session : null
  }

  async loadStoredFrom(conversationId: string, fromSeq: number): Promise<StoredSession | null> {
    const res = await this.client.json<{ ok: boolean; found: boolean; session: StoredSession | null }>(
      'GET',
      `/internal/ai-harness/sessions/${encodeURIComponent(conversationId)}?from_seq=${encodeURIComponent(String(fromSeq))}`,
    )
    return res.found ? res.session : null
  }

  async readStoredRevision(conversationId: string): Promise<string | null> {
    const res = await this.client.json<{ ok: boolean; revision: string | null }>(
      'GET',
      `/internal/ai-harness/sessions/${encodeURIComponent(conversationId)}/revision`,
    )
    return res.revision
  }

  async appendBatch(
    conversationId: string,
    meta: Partial<SessionHeader>,
    events: SessionEvent[],
    adminId?: number | null,
    harnessBootId?: string | null,
  ): Promise<{ revision: string; last_seq: number }> {
    const res = await this.client.json<{ ok: boolean; revision: string; last_seq: number }>(
      'POST',
      `/internal/ai-harness/sessions/${encodeURIComponent(conversationId)}/events`,
      {
        meta,
        events,
        admin_id: adminId ?? null,
        harness_boot_id: harnessBootId ?? null,
      },
    )
    return { revision: res.revision, last_seq: res.last_seq }
  }

  async commitRepair(
    conversationId: string,
    meta: Partial<SessionHeader>,
    tornFromSeq: number | null,
    closers: SessionEvent[],
    adminId?: number | null,
    harnessBootId?: string | null,
  ): Promise<{ revision: string; last_seq: number }> {
    const res = await this.client.json<{ ok: boolean; revision: string; last_seq: number }>(
      'POST',
      `/internal/ai-harness/sessions/${encodeURIComponent(conversationId)}/repair`,
      {
        meta,
        torn_from_seq: tornFromSeq,
        closers,
        admin_id: adminId ?? null,
        harness_boot_id: harnessBootId ?? null,
      },
    )
    return { revision: res.revision, last_seq: res.last_seq }
  }

  async listHeaders(adminId?: number | null, limit = 50): Promise<SessionHeader[]> {
    const query = new URLSearchParams({ limit: String(limit) })
    if (adminId) {
      query.set('admin_id', String(adminId))
    }
    const res = await this.client.json<{ ok: boolean; sessions: SessionHeader[] }>(
      'GET',
      `/internal/ai-harness/sessions?${query.toString()}`,
    )
    return res.sessions
  }
}

export const persistenceGeoflowPlugin: HarnessPlugin = {
  name: '@geoflow/dsh-persistence-geoflow',
  apply(ctx: HarnessContext): void {
    const client = ctx.get<LaravelInternalClient>('laravelClient')
    ctx.provide<PersistenceBackend>('persistence', new LaravelPersistenceBackend(client))
  },
}
