import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { once } from 'node:events'
import { createServer, request as httpRequest } from 'node:http'
import { describe, test } from 'node:test'
import { fileURLToPath } from 'node:url'
import { signRequest, verifyRequest } from '../src/auth/hmac.ts'
import { ToolRegistry } from '../src/core/tools.ts'
import { GeoflowPromptPolicy } from '../src/plugins/policy-geoflow.ts'
import { BUILTIN_GEO_SKILLS, findBuiltinSkill } from '../src/plugins/skills-geoflow.ts'
import { intersectRestrictions, SUBAGENT_PROFILES } from '../src/plugins/subagents-geoflow.ts'
import { runAnalyticsSandbox } from '../src/sandbox/code-runtime.ts'
import { bootGeoflowHarness } from '../src/server.ts'

describe('GEOFlow DeepSeek Harness runtime', () => {
  test('HMAC signer verifies valid requests and rejects tampered or expired requests', () => {
    const secret = 'test-secret-0123456789'
    const now = 1_750_000_000
    const headers = signRequest(secret, 'POST', '/sessions/conv-1/prompt', '{"a":1}', now)

    assert.equal(
      verifyRequest(
        secret,
        'POST',
        '/sessions/conv-1/prompt',
        '{"a":1}',
        headers['X-GEOFlow-Harness-Timestamp'],
        headers['X-GEOFlow-Harness-Signature'],
        now + 10,
      ),
      true,
    )

    assert.equal(
      verifyRequest(
        secret,
        'POST',
        '/sessions/conv-1/prompt',
        '{"a":2}',
        headers['X-GEOFlow-Harness-Timestamp'],
        headers['X-GEOFlow-Harness-Signature'],
        now + 10,
      ),
      false,
    )

    assert.equal(
      verifyRequest(
        secret,
        'POST',
        '/sessions/conv-1/prompt',
        '{"a":1}',
        headers['X-GEOFlow-Harness-Timestamp'],
        headers['X-GEOFlow-Harness-Signature'],
        now + 600,
      ),
      false,
    )
  })

  test('the process starts with the secret name Laravel uses and exits cleanly on SIGTERM', async () => {
    const { AI_WORKSPACE_HARNESS_SECRET, GEOFLOW_HARNESS_SECRET, ...env } = process.env
    const child = spawn(process.execPath, [fileURLToPath(new URL('../src/server.ts', import.meta.url))], {
      env: { ...env, GEOFLOW_AI_HARNESS_SECRET: 'start-secret-0123456789', GEOFLOW_HARNESS_PORT: '0' },
      stdio: ['ignore', 'pipe', 'inherit'],
    })
    const [output] = await once(child.stdout, 'data')
    assert.match(String(output), /listening on/)
    child.kill('SIGTERM')
    const [code] = await once(child, 'exit')
    assert.equal(code, 0)
  })

  test('ToolRegistry blocks host shell/fs tools from ever being registered', () => {
    const registry = new ToolRegistry()
    assert.throws(
      () =>
        registry.register({
          name: 'bash',
          description: 'forbidden',
          parameters: { type: 'object', properties: {} },
          execute: async () => ({ ok: true, data: null }),
        }),
      /Security violation/,
    )
  })

  test('Analytics worker sandbox executes async bindings and enforces maxBindingCalls and timeout', async () => {
    const okResult = await runAnalyticsSandbox(
      `
      const a = await geoflow.dashboardOverview({ days: 7 });
      const b = await geoflow.leadFunnel({ days: 7 });
      return {
        totalViews: a.views,
        conversionRate: Number(((b.leads / a.views) * 100).toFixed(2)),
        chart: {
          type: 'bar',
          title: '近7天流量与线索',
          labels: ['浏览量', '线索数'],
          series: [{ name: '数量', values: [a.views, b.leads] }],
        },
      };
      `,
      ['dashboardOverview', 'leadFunnel'],
      async (binding) => (binding === 'dashboardOverview' ? { views: 200 } : { leads: 15 }),
    )

    assert.equal(okResult.ok, true)
    assert.equal(okResult.bindingCalls, 2)
    assert.equal(okResult.value.totalViews, 200)
    assert.equal(okResult.value.conversionRate, 7.5)
    assert.equal(okResult.value.chart.type, 'bar')

    const callLimitResult = await runAnalyticsSandbox(
      `
      for (let i = 0; i < 5; i++) {
        await geoflow.dashboardOverview({});
      }
      return { done: true };
      `,
      ['dashboardOverview'],
      async () => ({ ok: true }),
      { maxBindingCalls: 2 },
    )
    assert.equal(callLimitResult.ok, false)
    assert.match(callLimitResult.error ?? '', /最多允许 2 次/)

    const timeoutResult = await runAnalyticsSandbox(
      `await new Promise(() => {});`,
      ['dashboardOverview'],
      async () => ({}),
      { wallTimeoutMs: 200 },
    )
    assert.equal(timeoutResult.ok, false)
    assert.match(timeoutResult.error ?? '', /墙钟超时/)

    // Verify VM isolation blocks process, fetch, and eval/Function escapes
    const isolationResult = await runAnalyticsSandbox(
      `return { hasProcess: typeof process !== 'undefined', hasFetch: typeof fetch !== 'undefined' };`,
      ['dashboardOverview'],
      async () => ({}),
    )
    assert.equal(isolationResult.ok, true)
    assert.equal(isolationResult.value.hasProcess, false)
    assert.equal(isolationResult.value.hasFetch, false)

    const evalBlocked = await runAnalyticsSandbox(
      `return eval('1 + 1');`,
      ['dashboardOverview'],
      async () => ({}),
    )
    assert.equal(evalBlocked.ok, false)
  })

  test('End-to-end Harness HTTP/SSE server runs multi-step ReAct loop with reasoning_content passback, sandbox, and persistence', async () => {
    const secret = 'e2e-shared-secret-987654321'
    const storedEvents = []
    let revision = 0
    let llmStep = 0
    let secondStepMessages = null

    const mockLaravel = createServer(async (req, res) => {
      const chunks = []
      for await (const c of req) chunks.push(c)
      const rawBody = Buffer.concat(chunks).toString('utf8')
      const url = new URL(req.url, 'http://127.0.0.1')

      assert.equal(
        verifyRequest(
          secret,
          req.method,
          url.pathname,
          rawBody,
          req.headers['x-geoflow-harness-timestamp'],
          req.headers['x-geoflow-harness-signature'],
        ),
        true,
        `Invalid HMAC on ${req.method} ${url.pathname}`,
      )

      if (req.method === 'GET' && url.pathname === '/internal/ai-harness/sessions/conv-e2e') {
        res.writeHead(200, { 'Content-Type': 'application/json' })
        res.end(
          JSON.stringify({
            ok: true,
            found: storedEvents.length > 0,
            session:
              storedEvents.length > 0
                ? {
                    meta: { id: 'conv-e2e', last_seq: storedEvents.length, revision },
                    events: storedEvents,
                    revision: `${revision}:${storedEvents.length}`,
                  }
                : null,
          }),
        )
        return
      }

      if (req.method === 'GET' && url.pathname === '/internal/ai-harness/sessions/conv-e2e/revision') {
        res.writeHead(200, { 'Content-Type': 'application/json' })
        res.end(JSON.stringify({ ok: true, revision: revision ? `${revision}:${storedEvents.length}` : null }))
        return
      }

      if (req.method === 'POST' && url.pathname === '/internal/ai-harness/sessions/conv-e2e/events') {
        const payload = JSON.parse(rawBody)
        storedEvents.push(...payload.events)
        revision += 1
        res.writeHead(200, { 'Content-Type': 'application/json' })
        res.end(JSON.stringify({ ok: true, revision: `${revision}:${storedEvents.length}`, last_seq: storedEvents.length }))
        return
      }

      if (req.method === 'POST' && url.pathname === '/internal/ai-harness/sandbox/read') {
        const payload = JSON.parse(rawBody)
        res.writeHead(200, { 'Content-Type': 'application/json' })
        res.end(
          JSON.stringify({
            ok: true,
            binding: payload.binding,
            data: { articles: 42, views: 1200 },
          }),
        )
        return
      }

      if (req.method === 'POST' && url.pathname === '/internal/ai-harness/llm/stream') {
        const payload = JSON.parse(rawBody)
        llmStep += 1
        res.writeHead(200, { 'Content-Type': 'text/event-stream' })
        if (llmStep === 1) {
          // Exercise exact PHP HarnessLlmBridgeService hyphenated wire format
          res.write(`data: ${JSON.stringify({ type: 'meta', provider: 'deepseek', model: 'deepseek-reasoner', model_record_id: 7 })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'reasoning-delta', delta: '先制定步骤再调用沙箱统计。' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'tool-call-start', callId: 'call_todo_1', name: 'todo_write' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'tool-call-delta', callId: 'call_todo_1', argumentsDelta: '{"items":[{"id":"1","content":"聚合浏览与文章数","status":"in_progress"}]}' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'tool-call-end', callId: 'call_todo_1' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'tool-call-start', callId: 'call_sb_1', name: 'geoflow_data_sandbox' })}\n\n`)
          res.write(
            `data: ${JSON.stringify({
              type: 'tool-call-delta',
              callId: 'call_sb_1',
              argumentsDelta: JSON.stringify({
                title: '文章与浏览量聚合',
                code: `const d = await geoflow.dashboardOverview({ days: 30 }); return { avgViews: Math.round(d.views / d.articles), chart: { type: 'bar', title: '核心指标', labels: ['文章', '浏览'], series: [{ name: '总量', values: [d.articles, d.views] }] } };`,
              }),
            })}\n\n`,
          )
          res.write(`data: ${JSON.stringify({ type: 'tool-call-end', callId: 'call_sb_1' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'usage', inputTokens: 120, outputTokens: 45, cacheReadTokens: 80 })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'finish', reason: 'tool-calls' })}\n\n`)
          res.end()
          return
        }

        secondStepMessages = payload.messages
        res.write(`data: ${JSON.stringify({ type: 'meta', provider: 'deepseek', model: 'deepseek-reasoner', model_record_id: 7 })}\n\n`)
        res.write(`data: ${JSON.stringify({ type: 'text-delta', delta: '分析完成：篇均浏览约 29 次。' })}\n\n`)
        res.write(`data: ${JSON.stringify({ type: 'finish', reason: 'stop' })}\n\n`)
        res.end()
        return
      }

      res.writeHead(404)
      res.end()
    })

    await new Promise((resolve) => mockLaravel.listen(0, '127.0.0.1', resolve))
    const laravelPort = mockLaravel.address().port

    const ctx = await bootGeoflowHarness({
      host: '127.0.0.1',
      port: 0,
      laravelBaseUrl: `http://127.0.0.1:${laravelPort}`,
      sharedSecret: secret,
    })

    const harnessPort = ctx.get('httpServer').address().port
    const harnessBase = `http://127.0.0.1:${harnessPort}`

    try {
      const health = await fetch(`${harnessBase}/health`).then((r) => r.json())
      assert.equal(health.ok, true)
      assert.ok(health.tools.includes('geoflow_data_sandbox'))
      assert.ok(!health.tools.includes('bash'))

      // Unsigned request must be rejected
      const unsigned = await fetch(`${harnessBase}/sessions/conv-e2e/prompt`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: '{}',
      })
      assert.equal(unsigned.status, 401)

      // Signed SSE turn
      const reqBody = JSON.stringify({
        actor: { admin_id: 1, auth_version: 1, role: 'super_admin', username: 'root' },
        prompt: '帮我统计近30天篇均浏览量并画图',
      })
      const sigHeaders = signRequest(secret, 'POST', '/sessions/conv-e2e/prompt', reqBody)
      const sseRes = await fetch(`${harnessBase}/sessions/conv-e2e/prompt`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', ...sigHeaders },
        body: reqBody,
      })
      assert.equal(sseRes.status, 200)
      const sseText = await sseRes.text()
      const events = sseText
        .split('\n\n')
        .map((block) => block.split('\n').find((l) => l.startsWith('data:')))
        .filter(Boolean)
        .map((line) => JSON.parse(line.slice(5).trim()))

      assert.ok(events.some((e) => e.type === 'reasoning'))
      assert.ok(events.some((e) => e.type === 'todo'))
      assert.ok(events.some((e) => e.type === 'tool_call' && e.tool === 'geoflow_data_sandbox'))
      assert.ok(events.some((e) => e.type === 'chart' && e.chart.title === '核心指标'))
      const doneEvent = events.find((e) => e.type === 'done')
      assert.ok(doneEvent)
      assert.match(doneEvent.content, /篇均浏览约 29 次/)

      // Verify reasoning_content passback and <untrusted_business_data> isolation in step 2
      assert.ok(Array.isArray(secondStepMessages))
      const assistantStep1 = secondStepMessages.find((m) => m.role === 'assistant')
      assert.equal(assistantStep1.reasoning_content, '先制定步骤再调用沙箱统计。')
      const sandboxToolMsg = secondStepMessages.find((m) => m.role === 'tool' && m.tool_call_id === 'call_sb_1')
      assert.match(sandboxToolMsg.content, /<untrusted_business_data source="geoflow_data_sandbox">/)
      assert.ok(storedEvents.length >= 4)

      // Laravel asks for `Connection: close` and only sees the last events once the socket ends
      const closing = httpRequest(`${harnessBase}/sessions/conv-e2e/prompt`, {
        method: 'POST',
        agent: false,
        headers: {
          'Content-Type': 'application/json',
          Connection: 'close',
          ...signRequest(secret, 'POST', '/sessions/conv-e2e/prompt', reqBody),
        },
      })
      closing.end(reqBody)
      const [closingRes] = await once(closing, 'response')
      closingRes.resume()
      await once(closingRes, 'end')
      assert.equal(closingRes.statusCode, 200)
      assert.equal(closingRes.headers.connection, 'close')
    } finally {
      await ctx.dispose()
      await new Promise((resolve) => mockLaravel.close(resolve))
    }
  })

  test('T2 approval suspends tool execution until resolved, and Taint-Escalation Guard promotes T1 to T2 after untrusted read', async () => {
    const secret = 'phase2-approval-secret-0123456789'
    const storedEvents = []
    let revision = 0
    let llmStep = 0
    let createdInteraction = null
    let kbCreated = false

    const mockLaravel = createServer(async (req, res) => {
      const chunks = []
      for await (const c of req) chunks.push(c)
      const rawBody = Buffer.concat(chunks).toString('utf8')
      const url = new URL(req.url, 'http://127.0.0.1')

      if (req.method === 'GET' && url.pathname === '/internal/ai-harness/sessions/conv-p2') {
        res.writeHead(200, { 'Content-Type': 'application/json' })
        res.end(JSON.stringify({ ok: true, found: false, session: null }))
        return
      }
      if (req.method === 'POST' && url.pathname === '/internal/ai-harness/sessions/conv-p2/events') {
        const payload = JSON.parse(rawBody)
        storedEvents.push(...payload.events)
        revision += 1
        res.writeHead(200, { 'Content-Type': 'application/json' })
        res.end(JSON.stringify({ ok: true, revision: `${revision}:${storedEvents.length}`, last_seq: storedEvents.length }))
        return
      }
      if (req.method === 'POST' && url.pathname === '/internal/ai-harness/interactions') {
        const payload = JSON.parse(rawBody)
        createdInteraction = {
          id: 'inter-taint-001',
          kind: payload.kind,
          title: payload.title,
          summary: payload.summary,
          tool_name: payload.tool_name,
          action_name: payload.action_name,
          payload: payload.payload,
        }
        res.writeHead(201, { 'Content-Type': 'application/json' })
        res.end(JSON.stringify({ ok: true, interaction: createdInteraction }))
        return
      }
      if (req.method === 'POST' && url.pathname === '/internal/ai-harness/capabilities/invoke') {
        const payload = JSON.parse(rawBody)
        if (payload.tool === 'geoflow_articles' && payload.action === 'list') {
          res.writeHead(200, { 'Content-Type': 'application/json' })
          res.end(JSON.stringify({ ok: true, tool: 'geoflow_articles', action: 'list', untrusted_external: true, data: { items: [] } }))
          return
        }
        if (payload.tool === 'geoflow_knowledge' && payload.action === 'create') {
          kbCreated = true
          res.writeHead(200, { 'Content-Type': 'application/json' })
          res.end(JSON.stringify({ ok: true, tool: 'geoflow_knowledge', action: 'create', untrusted_external: false, data: { id: 99 } }))
          return
        }
      }
      if (req.method === 'POST' && url.pathname === '/internal/ai-harness/llm/stream') {
        llmStep += 1
        res.writeHead(200, { 'Content-Type': 'text/event-stream' })
        if (llmStep === 1) {
          // Step 1: read untrusted articles list (taints session)
          res.write(`data: ${JSON.stringify({ type: 'tool-call-start', callId: 'c_art', name: 'geoflow_articles' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'tool-call-delta', callId: 'c_art', argumentsDelta: '{"action":"list"}' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'tool-call-end', callId: 'c_art' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'finish', reason: 'tool-calls' })}\n\n`)
        } else if (llmStep === 2) {
          // Step 2: attempt T1 geoflow_knowledge create -> must escalate to T2 approval!
          res.write(`data: ${JSON.stringify({ type: 'tool-call-start', callId: 'c_kb', name: 'geoflow_knowledge' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'tool-call-delta', callId: 'c_kb', argumentsDelta: '{"action":"create","name":"新知识库"}' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'tool-call-end', callId: 'c_kb' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'finish', reason: 'tool-calls' })}\n\n`)
        } else {
          res.write(`data: ${JSON.stringify({ type: 'text-delta', delta: '知识库已创建。' })}\n\n`)
          res.write(`data: ${JSON.stringify({ type: 'finish', reason: 'stop' })}\n\n`)
        }
        res.end()
        return
      }
      res.writeHead(404)
      res.end()
    })

    await new Promise((resolve) => mockLaravel.listen(0, '127.0.0.1', resolve))
    const laravelPort = mockLaravel.address().port
    const ctx = await bootGeoflowHarness({
      host: '127.0.0.1',
      port: 0,
      laravelBaseUrl: `http://127.0.0.1:${laravelPort}`,
      sharedSecret: secret,
    })
    const harnessPort = ctx.get('httpServer').address().port
    const harnessBase = `http://127.0.0.1:${harnessPort}`

    try {
      const reqBody = JSON.stringify({
        actor: { admin_id: 1, auth_version: 1, role: 'super_admin', username: 'root' },
        prompt: '先看文章列表再建知识库',
      })
      const sigHeaders = signRequest(secret, 'POST', '/sessions/conv-p2/prompt', reqBody)

      // Start SSE turn in background and approve the escalated T2 card once emitted
      const ssePromise = fetch(`${harnessBase}/sessions/conv-p2/prompt`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', ...sigHeaders },
        body: reqBody,
      }).then((r) => r.text())

      // Wait briefly for the T2 approval interaction to be created
      for (let i = 0; i < 40 && !createdInteraction; i += 1) {
        await new Promise((r) => setTimeout(r, 25))
      }
      assert.ok(createdInteraction, 'Expected T1 tool after untrusted read to escalate to T2 approval interaction')
      assert.equal(createdInteraction.kind, 'approval')
      assert.equal(createdInteraction.payload.taint_escalated, true)
      assert.equal(kbCreated, false, 'Tool must not execute before approval')

      const resolveBody = JSON.stringify({ decision: 'approved', payload: {} })
      const resolveHeaders = signRequest(secret, 'POST', '/sessions/conv-p2/interactions/inter-taint-001/resolve', resolveBody)
      const resolveRes = await fetch(`${harnessBase}/sessions/conv-p2/interactions/inter-taint-001/resolve`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', ...resolveHeaders },
        body: resolveBody,
      }).then((r) => r.json())
      assert.equal(resolveRes.woken, true)

      const sseText = await ssePromise
      assert.equal(kbCreated, true, 'Tool must execute after approval')
      assert.match(sseText, /event: interaction\n/)
      assert.match(sseText, /event: interaction_resolved\n/)
      assert.match(sseText, /知识库已创建/)
    } finally {
      await ctx.dispose()
      await new Promise((resolve) => mockLaravel.close(resolve))
    }
  })

  test('Phase 5: Subagent restrictions strictly intersect parent RBAC & block recursion, and 5 SOP Skills load cleanly', () => {
    assert.equal(BUILTIN_GEO_SKILLS.length, 5)
    assert.ok(findBuiltinSkill('visibility-gap-to-task'))
    assert.ok(findBuiltinSkill('system-health-doctor'))
    assert.equal(SUBAGENT_PROFILES.length, 4)

    const policy = new GeoflowPromptPolicy()
    const adminRestriction = policy.restrictionFor({ admin_id: 2, auth_version: 1, role: 'admin' })
    const geoAnalyst = SUBAGENT_PROFILES.find((p) => p.name === 'geo-analyst')
    const siteOps = SUBAGENT_PROFILES.find((p) => p.name === 'site-distribution-ops')

    // Normal admin delegating to geo-analyst must NOT inherit super_admin-only geoflow_ai_visibility or todo_write
    const analystForAdmin = intersectRestrictions(adminRestriction, geoAnalyst.allowlist)
    assert.ok(!analystForAdmin.allowlist.includes('geoflow_ai_visibility'))
    assert.ok(!analystForAdmin.allowlist.includes('delegate_subagent'))
    assert.ok(!analystForAdmin.allowlist.includes('todo_write'))
    assert.ok(analystForAdmin.allowlist.includes('geoflow_data_sandbox'))

    // Normal admin delegating to site-distribution-ops must NOT inherit super_admin-only geoflow_distribution
    const opsForAdmin = intersectRestrictions(adminRestriction, siteOps.allowlist)
    assert.ok(!opsForAdmin.allowlist.includes('geoflow_distribution'))
    assert.ok(opsForAdmin.allowlist.includes('geoflow_leads'))
  })
})
