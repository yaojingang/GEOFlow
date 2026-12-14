/**
 * Lightweight Cordis-compatible IoC Context for GEOFlow DeepSeek Harness runtime.
 * Supports service registration, plugin composition, and clean disposal.
 */
export type Disposer = () => void | Promise<void>

export interface HarnessPlugin<TConfig = void> {
  name: string
  apply: (ctx: HarnessContext, config: TConfig) => void | Promise<void>
}

export class HarnessContext {
  private readonly services = new Map<string, unknown>()
  private readonly disposers: Disposer[] = []
  private readonly plugins: string[] = []

  provide<T>(name: string, service: T): void {
    this.services.set(name, service)
  }

  get<T>(name: string): T {
    if (!this.services.has(name)) {
      throw new Error(`Harness service "${name}" is not registered in context.`)
    }
    return this.services.get(name) as T
  }

  has(name: string): boolean {
    return this.services.has(name)
  }

  onDispose(disposer: Disposer): void {
    this.disposers.push(disposer)
  }

  async use<TConfig>(plugin: HarnessPlugin<TConfig>, config?: TConfig): Promise<void> {
    this.plugins.push(plugin.name)
    await plugin.apply(this, config as TConfig)
  }

  loadedPlugins(): string[] {
    return [...this.plugins]
  }

  async dispose(): Promise<void> {
    const list = this.disposers.splice(0).reverse()
    for (const disposer of list) {
      await disposer()
    }
  }
}
