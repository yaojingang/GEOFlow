import { stripTypeScriptTypes } from 'node:module'
import { fileURLToPath } from 'node:url'
import { Worker } from 'node:worker_threads'

export interface SandboxLimits {
  maxOldGenerationSizeMb: number
  wallTimeoutMs: number
  computeTimeoutMs: number
  maxBindingCalls: number
  maxOutputBytes: number
}

export interface SandboxResult {
  ok: boolean
  value?: unknown
  logs: string[]
  bindingCalls: number
  error?: string
}

const DEFAULT_LIMITS: SandboxLimits = {
  maxOldGenerationSizeMb: 128,
  wallTimeoutMs: 15_000,
  computeTimeoutMs: 10_000,
  maxBindingCalls: 25,
  maxOutputBytes: 64 * 1024,
}

const STRIP_PREFIX = 'async function __geoflow_sandbox__(geoflow: any, console: any) {\n'
const STRIP_SUFFIX = '\n}'

function resolveWorkerPath(): string {
  const currentPath = new URL(import.meta.url).pathname
  if (currentPath.endsWith('.ts')) {
    return fileURLToPath(new URL('./worker.ts', import.meta.url))
  }
  return fileURLToPath(new URL('./sandbox-worker.mjs', import.meta.url))
}

function stripTsIfNeeded(code: string): string {
  try {
    const wrapped = `${STRIP_PREFIX}${code}${STRIP_SUFFIX}`
    const stripped = stripTypeScriptTypes(wrapped, { mode: 'strip' })
    if (stripped.startsWith(STRIP_PREFIX) && stripped.endsWith(STRIP_SUFFIX)) {
      return stripped.slice(STRIP_PREFIX.length, -STRIP_SUFFIX.length)
    }
    return code
  } catch {
    return code
  }
}

function clampOutputBytes(value: unknown, maxBytes: number): unknown {
  const serialized = JSON.stringify(value)
  if (serialized === undefined) {
    return null
  }
  if (Buffer.byteLength(serialized, 'utf8') <= maxBytes) {
    return JSON.parse(serialized)
  }
  return {
    truncated: true,
    preview: serialized.slice(0, Math.max(256, maxBytes - 128)),
    original_bytes: Buffer.byteLength(serialized, 'utf8'),
  }
}

/**
 * Isolated Worker-thread JavaScript/TypeScript analytics runtime modeled after
 * DeepSeek Harness `dsh-code-runtime-worker-thread`.
 */
export async function runAnalyticsSandbox(
  code: string,
  bindingNames: string[],
  invokeBinding: (binding: string, args: Record<string, unknown>) => Promise<unknown>,
  overrides: Partial<SandboxLimits> = {},
  signal?: AbortSignal,
): Promise<SandboxResult> {
  const limits: SandboxLimits = { ...DEFAULT_LIMITS, ...overrides }
  const jsCode = stripTsIfNeeded(code)
  const workerPath = resolveWorkerPath()

  return new Promise<SandboxResult>((resolve) => {
    let settled = false
    let bindingCalls = 0
    const worker = new Worker(workerPath, {
      env: {},
      workerData: {
        code: jsCode,
        bindingNames,
      },
      resourceLimits: {
        maxOldGenerationSizeMb: limits.maxOldGenerationSizeMb,
        maxYoungGenerationSizeMb: 32,
      },
    })

    const finish = (result: SandboxResult): void => {
      if (settled) {
        return
      }
      settled = true
      clearTimeout(wallTimer)
      clearInterval(eluInterval)
      signal?.removeEventListener('abort', onAbort)
      void worker.terminate()
      resolve(result)
    }

    const onAbort = (): void => {
      finish({ ok: false, logs: [], bindingCalls, error: '分析沙箱已被中止。' })
    }
    signal?.addEventListener('abort', onAbort, { once: true })

    const wallTimer = setTimeout(() => {
      finish({
        ok: false,
        logs: [],
        bindingCalls,
        error: `分析沙箱超出墙钟超时限制（${limits.wallTimeoutMs}ms）。`,
      })
    }, limits.wallTimeoutMs)

    const eluInterval = setInterval(() => {
      try {
        const elu = worker.performance.eventLoopUtilization()
        if (elu.active > limits.computeTimeoutMs) {
          finish({
            ok: false,
            logs: [],
            bindingCalls,
            error: `分析沙箱超出 CPU 活跃计算时长限制（${limits.computeTimeoutMs}ms）。`,
          })
        }
      } catch {
        // Worker may already be exiting
      }
    }, 50)

    worker.on('message', (msg: Record<string, unknown>) => {
      if (settled) {
        return
      }
      if (msg.type === 'binding_call') {
        const callId = Number(msg.id)
        const binding = String(msg.binding ?? '')
        const args = (msg.args && typeof msg.args === 'object' ? msg.args : {}) as Record<string, unknown>

        if (!bindingNames.includes(binding)) {
          worker.postMessage({
            type: 'binding_reply',
            id: callId,
            ok: false,
            error: `未知只读数据绑定：${binding}`,
          })
          return
        }

        if (bindingCalls >= limits.maxBindingCalls) {
          worker.postMessage({
            type: 'binding_reply',
            id: callId,
            ok: false,
            error: `单次沙箱执行最多允许 ${limits.maxBindingCalls} 次数据查询调用。`,
          })
          return
        }

        bindingCalls += 1
        invokeBinding(binding, args)
          .then((value) => {
            if (!settled) {
              worker.postMessage({ type: 'binding_reply', id: callId, ok: true, value })
            }
          })
          .catch((error: unknown) => {
            if (!settled) {
              worker.postMessage({
                type: 'binding_reply',
                id: callId,
                ok: false,
                error: error instanceof Error ? error.message : String(error),
              })
            }
          })
        return
      }

      if (msg.type === 'done') {
        const logs = Array.isArray(msg.logs) ? (msg.logs as string[]) : []
        if (msg.ok) {
          finish({
            ok: true,
            value: clampOutputBytes(msg.value, limits.maxOutputBytes),
            logs,
            bindingCalls,
          })
        } else {
          finish({
            ok: false,
            logs,
            bindingCalls,
            error: String(msg.error ?? '沙箱执行失败'),
          })
        }
      }
    })

    worker.on('error', (err) => {
      finish({
        ok: false,
        logs: [],
        bindingCalls,
        error: err.message || '沙箱 Worker 运行异常',
      })
    })

    worker.on('exit', (code) => {
      if (!settled) {
        finish({
          ok: false,
          logs: [],
          bindingCalls,
          error: `沙箱 Worker 异常退出（code=${code}，可能触发 128MB 内存限制）。`,
        })
      }
    })
  })
}
