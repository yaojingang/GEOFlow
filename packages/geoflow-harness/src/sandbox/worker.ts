import vm from 'node:vm'
import { parentPort, workerData } from 'node:worker_threads'

interface WorkerBoot {
  code: string
  bindingNames: string[]
}

interface HostReply {
  type: 'binding_reply'
  id: number
  ok: boolean
  value?: unknown
  error?: string
}

const port = parentPort
if (!port) {
  throw new Error('sandbox-worker must be executed inside a Worker thread.')
}

const boot = workerData as WorkerBoot
const pending = new Map<number, { resolve: (val: unknown) => void; reject: (err: Error) => void }>()
let nextCallId = 1
const logs: string[] = []

port.on('message', (msg: HostReply) => {
  if (msg?.type !== 'binding_reply') {
    return
  }
  const entry = pending.get(msg.id)
  if (!entry) {
    return
  }
  pending.delete(msg.id)
  if (msg.ok) {
    entry.resolve(msg.value)
  } else {
    entry.reject(new Error(msg.error ?? 'Binding call failed'))
  }
})

function invokeBinding(binding: string, args: Record<string, unknown> = {}): Promise<unknown> {
  return new Promise((resolve, reject) => {
    const id = nextCallId++
    pending.set(id, { resolve, reject })
    port!.postMessage({
      type: 'binding_call',
      id,
      binding,
      args: args && typeof args === 'object' ? args : {},
    })
  })
}

function safeFormatArg(value: unknown): string {
  if (typeof value === 'string') {
    return value
  }
  try {
    return JSON.stringify(value)
  } catch {
    return String(value)
  }
}

const geoflow: Record<string, (args?: Record<string, unknown>) => Promise<unknown>> = Object.create(null)
for (const name of boot.bindingNames) {
  geoflow[name] = (args?: Record<string, unknown>) => invokeBinding(name, args ?? {})
}
Object.freeze(geoflow)

const sandboxConsole = Object.freeze({
  log: (...args: unknown[]) => {
    if (logs.length < 100) {
      logs.push(args.map(safeFormatArg).join(' '))
    }
  },
  warn: (...args: unknown[]) => {
    if (logs.length < 100) {
      logs.push('[warn] ' + args.map(safeFormatArg).join(' '))
    }
  },
})

try {
  // Double-layer isolation: Worker thread (128MB heap + ELU/wall timeout + terminate)
  // + isolated VM context with codeGeneration disabled (blocks eval/Function/process/fetch).
  const vmContext = vm.createContext(
    {
      geoflow,
      console: sandboxConsole,
    },
    {
      name: 'geoflow-data-sandbox',
      codeGeneration: { strings: false, wasm: false },
    },
  )

  const script = new vm.Script(`(async () => {\n"use strict";\n${boot.code}\n})()`, {
    filename: 'geoflow-sandbox.js',
  })
  const value = await script.runInContext(vmContext)
  port.postMessage({ type: 'done', ok: true, value, logs })
} catch (error) {
  const message = error instanceof Error ? error.message : String(error)
  port.postMessage({ type: 'done', ok: false, error: message, logs })
}
