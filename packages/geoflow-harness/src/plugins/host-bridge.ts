import { createServer, type IncomingMessage, type Server, type ServerResponse } from 'node:http'
import { HEADER_SIGNATURE, HEADER_TIMESTAMP, verifyRequest } from '../auth/hmac.ts'
import type { AgentLoop } from '../core/agent-loop.ts'
import type { HarnessContext, HarnessPlugin } from '../core/context.ts'
import type { InteractionCoordinator } from '../core/interactions.ts'
import type { SessionManager } from '../core/session.ts'
import type { ToolRegistry } from '../core/tools.ts'
import type { ActorIdentity, ButlerSseEvent } from '../core/types.ts'

export interface HostBridgeConfig {
  host: string
  port: number
  sharedSecret: string
}

async function readBody(req: IncomingMessage, maxBytes = 2 * 1024 * 1024): Promise<string> {
  return new Promise((resolve, reject) => {
    const chunks: Buffer[] = []
    let total = 0
    req.on('data', (chunk: Buffer) => {
      total += chunk.length
      if (total > maxBytes) {
        reject(new Error('Request body too large'))
        req.destroy()
        return
      }
      chunks.push(chunk)
    })
    req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')))
    req.on('error', reject)
  })
}

function sendJson(res: ServerResponse, status: number, payload: Record<string, unknown>): void {
  const body = JSON.stringify(payload)
  res.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Content-Length': Buffer.byteLength(body),
    'Cache-Control': 'no-store',
  })
  res.end(body)
}

function writeSse(res: ServerResponse, event: ButlerSseEvent): void {
  if (res.writableEnded || res.destroyed) {
    return
  }
  res.write(`event: ${event.type}\ndata: ${JSON.stringify(event)}\n\n`)
}

export function createHostBridgeServer(ctx: HarnessContext, config: HostBridgeConfig): Server {
  const sessions = ctx.get<SessionManager>('sessions')
  const agentLoop = ctx.get<AgentLoop>('agentLoop')
  const tools = ctx.get<ToolRegistry>('tools')
  const interactions = ctx.has('interactions') ? ctx.get<InteractionCoordinator>('interactions') : undefined

  return createServer(async (req, res) => {
    const method = (req.method ?? 'GET').toUpperCase()
    const url = new URL(req.url ?? '/', `http://${req.headers.host || '127.0.0.1'}`)
    const pathname = url.pathname

    if (method === 'GET' && pathname === '/health') {
      sendJson(res, 200, {
        ok: true,
        service: 'geoflow-harness',
        boot_id: sessions.bootId,
        plugins: ctx.loadedPlugins(),
        tools: tools.listNames(),
      })
      return
    }

    let rawBody = ''
    try {
      rawBody = method === 'GET' ? '' : await readBody(req)
    } catch (error) {
      sendJson(res, 413, { ok: false, error: error instanceof Error ? error.message : 'Body read failed' })
      return
    }

    const ts = typeof req.headers[HEADER_TIMESTAMP] === 'string' ? req.headers[HEADER_TIMESTAMP] : undefined
    const sig = typeof req.headers[HEADER_SIGNATURE] === 'string' ? req.headers[HEADER_SIGNATURE] : undefined
    if (!verifyRequest(config.sharedSecret, method, pathname, rawBody, ts, sig)) {
      sendJson(res, 401, { ok: false, error: 'Invalid Harness HMAC signature.' })
      return
    }

    const promptMatch = pathname.match(/^\/sessions\/([A-Za-z0-9\-_]+)\/prompt$/)
    if (method === 'POST' && promptMatch) {
      const conversationId = decodeURIComponent(promptMatch[1])
      let parsed: Record<string, unknown>
      try {
        parsed = rawBody ? (JSON.parse(rawBody) as Record<string, unknown>) : {}
      } catch {
        sendJson(res, 400, { ok: false, error: 'Invalid JSON payload.' })
        return
      }

      const actor = parsed.actor as ActorIdentity | undefined
      const prompt = typeof parsed.prompt === 'string' ? parsed.prompt.trim() : ''
      if (!actor || !actor.admin_id || !actor.auth_version || !prompt) {
        sendJson(res, 422, { ok: false, error: 'Missing required actor or prompt.' })
        return
      }

      res.writeHead(200, {
        'Content-Type': 'text/event-stream; charset=utf-8',
        'Cache-Control': 'no-cache, no-store, private',
        Connection: 'keep-alive',
        'X-Accel-Buffering': 'no',
      })

      const heartbeat = setInterval(() => {
        if (!res.writableEnded && !res.destroyed) {
          res.write(': keepalive\n\n')
        }
      }, 15_000)

      req.on('close', () => {
        sessions.getCached(conversationId)?.cancelTurn()
      })

      try {
        await agentLoop.runTurn({
          conversationId,
          actor,
          prompt,
          requestedModelId: typeof parsed.requested_model_id === 'number' ? parsed.requested_model_id : null,
          maxSteps: typeof parsed.max_steps === 'number' ? parsed.max_steps : undefined,
          emit: (event) => writeSse(res, event),
        })
      } catch (error) {
        writeSse(res, {
          type: 'error',
          code: 'HARNESS_RUNTIME_ERROR',
          message: error instanceof Error ? error.message : String(error),
        })
      } finally {
        clearInterval(heartbeat)
        if (!res.writableEnded) {
          res.end()
        }
      }
      return
    }

    const steerMatch = pathname.match(/^\/sessions\/([A-Za-z0-9\-_]+)\/steer$/)
    if (method === 'POST' && steerMatch) {
      const conversationId = decodeURIComponent(steerMatch[1])
      let parsed: Record<string, unknown> = {}
      try {
        parsed = rawBody ? (JSON.parse(rawBody) as Record<string, unknown>) : {}
      } catch {
        sendJson(res, 400, { ok: false, error: 'Invalid JSON payload.' })
        return
      }
      const message = typeof parsed.message === 'string' ? parsed.message.trim() : ''
      const session = sessions.getCached(conversationId)
      if (!session || !message) {
        sendJson(res, 404, { ok: false, error: 'Active session not found or empty steer message.' })
        return
      }
      session.enqueueSteer(message)
      sendJson(res, 200, { ok: true })
      return
    }

    const cancelMatch = pathname.match(/^\/sessions\/([A-Za-z0-9\-_]+)\/cancel$/)
    if (method === 'POST' && cancelMatch) {
      const conversationId = decodeURIComponent(cancelMatch[1])
      const cancelled = sessions.getCached(conversationId)?.cancelTurn() ?? false
      sendJson(res, 200, { ok: true, cancelled })
      return
    }

    const resolveInteractionMatch = pathname.match(/^\/sessions\/([A-Za-z0-9\-_]+)\/interactions\/([A-Za-z0-9\-_]+)\/resolve$/)
    if (method === 'POST' && resolveInteractionMatch) {
      const interactionId = decodeURIComponent(resolveInteractionMatch[2])
      let parsed: Record<string, unknown> = {}
      try {
        parsed = rawBody ? (JSON.parse(rawBody) as Record<string, unknown>) : {}
      } catch {
        sendJson(res, 400, { ok: false, error: 'Invalid JSON payload.' })
        return
      }
      const rawDecision = String(parsed.decision ?? '')
      const decision =
        rawDecision === 'approved' || rawDecision === 'answered' || rawDecision === 'rejected'
          ? rawDecision
          : 'rejected'
      const payload = parsed.payload && typeof parsed.payload === 'object' ? (parsed.payload as Record<string, unknown>) : {}
      const woken = interactions ? interactions.resolve(interactionId, { decision, payload }) : false
      sendJson(res, 200, { ok: true, woken })
      return
    }

    sendJson(res, 404, { ok: false, error: 'Not found' })
  })
}

export const hostBridgePlugin: HarnessPlugin<HostBridgeConfig> = {
  name: '@geoflow/dsh-host-bridge',
  async apply(ctx: HarnessContext, config: HostBridgeConfig): Promise<void> {
    const server = createHostBridgeServer(ctx, config)
    await new Promise<void>((resolve, reject) => {
      server.once('error', reject)
      server.listen(config.port, config.host, () => {
        server.off('error', reject)
        resolve()
      })
    })
    ctx.provide('httpServer', server)
    ctx.onDispose(
      () =>
        new Promise<void>((resolve) => {
          server.close(() => resolve())
        }),
    )
  },
}
