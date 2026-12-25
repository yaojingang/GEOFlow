import { AgentLoop, type PromptPolicy } from './core/agent-loop.ts'
import { HarnessContext } from './core/context.ts'
import { InteractionCoordinator } from './core/interactions.ts'
import { SessionManager } from './core/session.ts'
import { ToolRegistry } from './core/tools.ts'
import type { LlmService, PersistenceBackend } from './core/types.ts'
import { hostBridgePlugin } from './plugins/host-bridge.ts'
import { LaravelInternalClient } from './plugins/laravel-client.ts'
import { llmGeoflowPlugin } from './plugins/llm-geoflow.ts'
import { persistenceGeoflowPlugin } from './plugins/persistence-geoflow.ts'
import { policyGeoflowPlugin } from './plugins/policy-geoflow.ts'
import { skillsGeoflowPlugin } from './plugins/skills-geoflow.ts'
import { subagentsGeoflowPlugin } from './plugins/subagents-geoflow.ts'
import { toolsGeoflowPlugin } from './plugins/tools-geoflow.ts'

export interface HarnessRuntimeConfig {
  host: string
  port: number
  laravelBaseUrl: string
  sharedSecret: string
  sandboxMemoryMb?: number
  sandboxTimeoutMs?: number
  sandboxMaxCalls?: number
}

export async function bootGeoflowHarness(config: HarnessRuntimeConfig): Promise<HarnessContext> {
  if (!config.sharedSecret) {
    throw new Error('GEOFLOW_AI_HARNESS_SECRET must be configured.')
  }

  const ctx = new HarnessContext()
  ctx.provide(
    'laravelClient',
    new LaravelInternalClient({
      baseUrl: config.laravelBaseUrl,
      sharedSecret: config.sharedSecret,
    }),
  )
  ctx.provide('tools', new ToolRegistry())

  await ctx.use(persistenceGeoflowPlugin)
  await ctx.use(llmGeoflowPlugin)
  await ctx.use(policyGeoflowPlugin)
  await ctx.use(toolsGeoflowPlugin, {
    sandboxLimits: {
      maxOldGenerationSizeMb: config.sandboxMemoryMb ?? 128,
      wallTimeoutMs: config.sandboxTimeoutMs ?? 15_000,
      maxBindingCalls: config.sandboxMaxCalls ?? 25,
    },
  })
  await ctx.use(skillsGeoflowPlugin)
  await ctx.use(subagentsGeoflowPlugin)

  const sessions = new SessionManager(ctx.get<PersistenceBackend>('persistence'))
  ctx.provide('sessions', sessions)

  const interactions = new InteractionCoordinator(
    ctx.get<LaravelInternalClient>('laravelClient'),
    sessions.bootId,
  )
  ctx.provide('interactions', interactions)

  const agentLoop = new AgentLoop(
    sessions,
    ctx.get<LlmService>('llm'),
    ctx.get<ToolRegistry>('tools'),
    ctx.get<PromptPolicy>('policy'),
    interactions,
  )
  ctx.provide('agentLoop', agentLoop)

  await ctx.use(hostBridgePlugin, {
    host: config.host,
    port: config.port,
    sharedSecret: config.sharedSecret,
  })

  return ctx
}

const isMain = process.argv[1] && new URL(`file://${process.argv[1]}`).href === import.meta.url
if (isMain) {
  const host = process.env.GEOFLOW_HARNESS_HOST || '127.0.0.1'
  const port = Number.parseInt(process.env.GEOFLOW_HARNESS_PORT || '3081', 10)
  const laravelBaseUrl = process.env.GEOFLOW_LARAVEL_INTERNAL_URL || process.env.APP_URL || 'http://127.0.0.1:8000'
  // GEOFLOW_AI_HARNESS_SECRET is the name Laravel reads; the others are kept for existing setups.
  const sharedSecret =
    process.env.GEOFLOW_AI_HARNESS_SECRET || process.env.GEOFLOW_HARNESS_SECRET || process.env.AI_WORKSPACE_HARNESS_SECRET || ''

  if (!sharedSecret) {
    console.log('[geoflow-harness] GEOFLOW_AI_HARNESS_SECRET not configured; standing by idle.')
    const idle = setInterval(() => {}, 3_600_000)
    const stopIdle = () => {
      clearInterval(idle)
      process.exit(0)
    }
    process.on('SIGINT', stopIdle)
    process.on('SIGTERM', stopIdle)
  } else {
    bootGeoflowHarness({
      host,
      port,
      laravelBaseUrl,
      sharedSecret,
      sandboxMemoryMb: Number.parseInt(process.env.AI_WORKSPACE_HARNESS_SANDBOX_MEMORY_MB || '128', 10),
      sandboxTimeoutMs: Number.parseInt(process.env.AI_WORKSPACE_HARNESS_SANDBOX_TIMEOUT_MS || '15000', 10),
      sandboxMaxCalls: Number.parseInt(process.env.AI_WORKSPACE_HARNESS_SANDBOX_MAX_CALLS || '25', 10),
    })
      .then((ctx) => {
        const shutdown = async () => {
          await ctx.dispose()
          process.exit(0)
        }
        process.on('SIGINT', shutdown)
        process.on('SIGTERM', shutdown)
        console.log(`[geoflow-harness] listening on http://${host}:${port} (laravel=${laravelBaseUrl})`)
      })
      .catch((error) => {
        console.error('[geoflow-harness] failed to start:', error)
        process.exit(1)
      })
  }
}
