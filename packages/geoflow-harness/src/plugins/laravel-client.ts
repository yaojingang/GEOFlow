import { signRequest } from '../auth/hmac.ts'

export interface LaravelClientConfig {
  baseUrl: string
  sharedSecret: string
  timeoutMs?: number
}

export class LaravelInternalClient {
  private readonly baseUrl: string
  private readonly sharedSecret: string
  private readonly timeoutMs: number

  constructor(config: LaravelClientConfig) {
    this.baseUrl = config.baseUrl.replace(/\/+$/, '')
    this.sharedSecret = config.sharedSecret
    this.timeoutMs = config.timeoutMs ?? 60_000
  }

  async json<T>(
    method: 'GET' | 'POST',
    pathWithQuery: string,
    body?: Record<string, unknown>,
    signal?: AbortSignal,
  ): Promise<T> {
    const normalized = pathWithQuery.startsWith('/') ? pathWithQuery : `/${pathWithQuery}`
    const pathOnly = normalized.split('?')[0]
    const rawBody = method === 'GET' ? '' : JSON.stringify(body ?? {})
    const headers: Record<string, string> = {
      Accept: 'application/json',
      ...signRequest(this.sharedSecret, method, pathOnly, rawBody),
    }
    if (method !== 'GET') {
      headers['Content-Type'] = 'application/json'
    }

    const controller = new AbortController()
    const timer = setTimeout(() => controller.abort(new Error('Laravel internal request timeout')), this.timeoutMs)
    const onExternalAbort = (): void => controller.abort(signal?.reason)
    signal?.addEventListener('abort', onExternalAbort, { once: true })

    try {
      const response = await fetch(`${this.baseUrl}${normalized}`, {
        method,
        headers,
        body: method === 'GET' ? undefined : rawBody,
        signal: controller.signal,
      })

      const text = await response.text()
      let parsed: Record<string, unknown> = {}
      try {
        parsed = text ? (JSON.parse(text) as Record<string, unknown>) : {}
      } catch {
        throw new Error(`Invalid JSON from Laravel internal API (${response.status}): ${text.slice(0, 200)}`)
      }

      if (!response.ok) {
        const message = typeof parsed.error === 'string' ? parsed.error : `Laravel internal API error (${response.status})`
        throw new Error(message)
      }

      return parsed as T
    } finally {
      clearTimeout(timer)
      signal?.removeEventListener('abort', onExternalAbort)
    }
  }

  async *streamSse<T>(
    path: string,
    body: Record<string, unknown>,
    signal?: AbortSignal,
  ): AsyncGenerator<T, void, unknown> {
    const normalized = path.startsWith('/') ? path : `/${path}`
    const pathOnly = normalized.split('?')[0]
    const rawBody = JSON.stringify(body)
    const headers: Record<string, string> = {
      Accept: 'text/event-stream',
      'Content-Type': 'application/json',
      ...signRequest(this.sharedSecret, 'POST', pathOnly, rawBody),
    }

    const response = await fetch(`${this.baseUrl}${normalized}`, {
      method: 'POST',
      headers,
      body: rawBody,
      signal,
    })

    if (!response.ok || !response.body) {
      const text = await response.text().catch(() => '')
      let message = `Laravel LLM bridge failed (${response.status})`
      try {
        const parsed = JSON.parse(text) as Record<string, unknown>
        if (typeof parsed.error === 'string' && parsed.error) {
          message = parsed.error
        }
      } catch {
        // keep default message
      }
      throw new Error(message)
    }

    const reader = response.body.getReader()
    const decoder = new TextDecoder()
    let buffer = ''

    try {
      while (true) {
        const { done, value } = await reader.read()
        if (done) {
          break
        }
        buffer += decoder.decode(value, { stream: true })
        const lines = buffer.split(/\r?\n/)
        buffer = lines.pop() ?? ''

        for (const rawLine of lines) {
          const line = rawLine.trim()
          if (!line.startsWith('data:')) {
            continue
          }
          const payload = line.slice(5).trim()
          if (!payload || payload === '[DONE]') {
            continue
          }
          yield JSON.parse(payload) as T
        }
      }

      const trailing = buffer.trim()
      if (trailing.startsWith('data:')) {
        const payload = trailing.slice(5).trim()
        if (payload && payload !== '[DONE]') {
          yield JSON.parse(payload) as T
        }
      }
    } finally {
      reader.releaseLock()
    }
  }
}
