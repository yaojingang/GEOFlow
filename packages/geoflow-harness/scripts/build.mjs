import { mkdir } from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { build } from 'esbuild'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const packageDir = path.resolve(__dirname, '..')
const distDir = path.join(packageDir, 'dist')

await mkdir(distDir, { recursive: true })

const common = {
  bundle: true,
  platform: 'node',
  target: 'node22',
  format: 'esm',
  sourcemap: false,
  logLevel: 'info',
}

await Promise.all([
  build({
    ...common,
    entryPoints: [path.join(packageDir, 'src/server.ts')],
    outfile: path.join(distDir, 'server.mjs'),
  }),
  build({
    ...common,
    entryPoints: [path.join(packageDir, 'src/sandbox/worker.ts')],
    outfile: path.join(distDir, 'sandbox-worker.mjs'),
  }),
])
