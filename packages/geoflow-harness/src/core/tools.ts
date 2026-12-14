import type {
  ToolDefinition,
  ToolExecutionContext,
  ToolExecutionResult,
  ToolGuard,
  ToolPresentation,
  ToolRestriction,
  ToolSchema,
} from './types.ts'

const FORBIDDEN_HOST_TOOLS = new Set([
  'bash',
  'shell',
  'exec',
  'run_command',
  'read_file',
  'write_file',
  'edit_file',
  'grep',
  'glob',
  'ls',
  'webfetch',
  'websearch',
])

export class ToolRegistry {
  private readonly tools = new Map<string, ToolDefinition>()
  private readonly guards: ToolGuard[] = []

  register(tool: ToolDefinition): void {
    const normalized = tool.name.trim().toLowerCase()
    if (FORBIDDEN_HOST_TOOLS.has(normalized)) {
      throw new Error(`Security violation: host tool "${tool.name}" is forbidden in GEOFlow Harness runtime.`)
    }
    this.tools.set(tool.name, tool)
  }

  addGuard(guard: ToolGuard): void {
    this.guards.push(guard)
  }

  get(name: string): ToolDefinition | undefined {
    return this.tools.get(name)
  }

  listNames(): string[] {
    return [...this.tools.keys()]
  }

  schemasFor(restriction?: ToolRestriction): ToolSchema[] {
    const allowed: ToolSchema[] = []
    for (const tool of this.tools.values()) {
      if (!this.isAllowedByRestriction(tool.name, restriction)) {
        continue
      }
      allowed.push({
        name: tool.name,
        description: tool.description,
        parameters: tool.parameters,
      })
    }
    return allowed
  }

  isAllowedByRestriction(toolName: string, restriction?: ToolRestriction): boolean {
    if (!restriction) {
      return true
    }
    if (restriction.denylist && restriction.denylist.includes(toolName)) {
      return false
    }
    if (restriction.allowlist && !restriction.allowlist.includes(toolName)) {
      return false
    }
    return true
  }

  presentCall(tool: ToolDefinition, args: Record<string, unknown>): ToolPresentation {
    if (tool.presentCall) {
      return tool.presentCall(args)
    }
    return {
      label: tool.name,
      summary: `调用工具 ${tool.name}`,
      kind: 'read',
    }
  }

  presentResult(tool: ToolDefinition, args: Record<string, unknown>, result: ToolExecutionResult): ToolPresentation {
    if (tool.presentResult) {
      return tool.presentResult(args, result)
    }
    return {
      label: tool.name,
      summary: result.ok ? `${tool.name} 执行完成` : `${tool.name} 执行失败：${result.error ?? '未知错误'}`,
      kind: 'read',
    }
  }

  async execute(
    toolName: string,
    args: Record<string, unknown>,
    execCtx: ToolExecutionContext,
    restriction?: ToolRestriction,
  ): Promise<{ tool?: ToolDefinition; result: ToolExecutionResult; callView: ToolPresentation; resultView: ToolPresentation }> {
    const tool = this.tools.get(toolName)
    if (!tool) {
      const result: ToolExecutionResult = {
        ok: false,
        data: null,
        error: `未知工具：${toolName}`,
      }
      return {
        result,
        callView: { label: toolName, summary: `尝试调用未知工具 ${toolName}` },
        resultView: { label: toolName, summary: result.error! },
      }
    }

    const callView = this.presentCall(tool, args)

    if (!this.isAllowedByRestriction(tool.name, restriction)) {
      const result: ToolExecutionResult = {
        ok: false,
        data: null,
        error: `当前管理员角色无权调用工具 ${tool.name}。`,
      }
      return { tool, result, callView, resultView: this.presentResult(tool, args, result) }
    }

    for (const guard of this.guards) {
      const decision = await guard(tool, args, execCtx)
      if (!decision.allowed) {
        const result: ToolExecutionResult = {
          ok: false,
          data: null,
          error: decision.reason,
        }
        return { tool, result, callView, resultView: this.presentResult(tool, args, result) }
      }
    }

    try {
      const result = await tool.execute(args, execCtx)
      return {
        tool,
        result,
        callView,
        resultView: this.presentResult(tool, args, result),
      }
    } catch (error) {
      const message = error instanceof Error ? error.message : String(error)
      const result: ToolExecutionResult = {
        ok: false,
        data: null,
        error: message,
      }
      return {
        tool,
        result,
        callView,
        resultView: this.presentResult(tool, args, result),
      }
    }
  }
}
