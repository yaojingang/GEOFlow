import type { HarnessContext, HarnessPlugin } from '../core/context.ts'
import type { ToolRegistry } from '../core/tools.ts'

export interface BuiltinSkill {
  name: string
  title: string
  description: string
  sop: string
}

export const BUILTIN_GEO_SKILLS: ReadonlyArray<BuiltinSkill> = [
  {
    name: 'visibility-gap-to-task',
    title: 'AI 可见性差距诊断到生产任务闭环',
    description: '诊断品牌在 AI 搜索引擎中的可见性短板，自动规划词库/标题库扩充并生成生产任务方案。',
    sop: [
      '# SOP: visibility-gap-to-task',
      '1. 使用 `todo_write` 拆解 4 个步骤：可见性诊断 -> 内容缺口归因 -> 方案审阅 -> 建库与任务草稿。',
      '2. 调用 `geoflow_ai_visibility`（或 `geoflow_data_sandbox`）聚合近 30 天各引擎提及率与竞品差距。',
      '3. 调用 `submit_plan_review` 向管理员提交词库/标题库扩充与任务创建方案，等待批准。',
      '4. 批准后调用 `geoflow_materials` 与 `geoflow_tasks` (`create_draft`) 落地，并汇报下一步启动建议。',
    ].join('\n'),
  },
  {
    name: 'new-project-onboarding',
    title: '新项目标准化冷启动接入',
    description: '创建新项目、导入企业知识库文档、初始化词库/标题库并准备首个内容生产任务。',
    sop: [
      '# SOP: new-project-onboarding',
      '1. 先用 `geoflow_projects` (`list`) 检查是否已有同名项目。',
      '2. 若缺少关键参数（项目名称、核心业务关键词、目标站点），调用 `ask_user_question` 收集。',
      '3. 调用 `submit_plan_review` 确认冷启动步骤（新建项目 -> 建知识库/导入附件 -> 建词库/标题库 -> 建任务草稿）。',
      '4. 逐步执行并及时更新 `todo_write` 状态，最终输出项目配置核对表。',
    ].join('\n'),
  },
  {
    name: 'city-matrix-rollout',
    title: '城市分站矩阵安全分批上线',
    description: '查询目标行政区划、检测泛解析通配符 DNS、盘点现有分站并制定分批上线计划。',
    sop: [
      '# SOP: city-matrix-rollout',
      '1. 调用 `geoflow_subsites_hosted` (`list_regions`) 核对目标城市行政区划代码。',
      '2. 调用 `geoflow_subsites_hosted` (`check_wildcard_dns`) 验证泛解析 DNS 就绪状态。',
      '3. 调用 `geoflow_subsites_hosted` (`list_subsites`) 盘点已绑定分站，使用 `submit_plan_review` 确认上线批次后再执行 `batch_subsites`。',
    ].join('\n'),
  },
  {
    name: 'safe-channel-and-url-governance',
    title: '多站分发渠道与 URL 变更安全治理',
    description: '对外部渠道进行健康探活、排查失败分发队列并预检站点固定链接治理范围。',
    sop: [
      '# SOP: safe-channel-and-url-governance',
      '1. 调用 `geoflow_distribution` (`list_channels` / `health_check`) 检查各外部分发渠道连通性。',
      '2. 调用 `geoflow_distribution` (`list_distributions`, `status=failed`) 定位失败记录。',
      '3. 若涉及固定链接变更，先调用 `geoflow_url_governance` (`list_sites`) 盘点受影响站点，绝不跳过 T2/T3 人工确认。',
    ].join('\n'),
  },
  {
    name: 'system-health-doctor',
    title: 'GEOFlow 全链路系统健康体检与自愈',
    description: '一站式巡检仪表盘健康、任务队列、AI 模型配额、分发异常与系统更新器状态，按需执行白名单自愈。',
    sop: [
      '# SOP: system-health-doctor',
      '1. 委派 `geo-analyst` 子代理或直接调用 `geoflow_dashboard_analytics` (`dashboard_overview`) 汇总健康指标。',
      '2. 调用 `geoflow_ai_governance_ops` (`list_ai_models`, `updater_availability`) 检查模型配额与更新器状态。',
      '3. 汇总异常项与根因；如需清理缓存或过期工作区数据，通过 `geoflow_ai_governance_ops` (`safe_self_heal`) 触发 T2 确认后执行。',
    ].join('\n'),
  },
]

export function findBuiltinSkill(name: string): BuiltinSkill | undefined {
  const normalized = name.trim().toLowerCase()
  return BUILTIN_GEO_SKILLS.find((s) => s.name === normalized)
}

export const skillsGeoflowPlugin: HarnessPlugin = {
  name: '@geoflow/dsh-skills-geoflow',
  apply(ctx: HarnessContext): void {
    const tools = ctx.get<ToolRegistry>('tools')

    tools.register({
      name: 'load_geoflow_skill',
      description: `按需加载 GEOFlow 内置运营 SOP Skill（可用：${BUILTIN_GEO_SKILLS.map((s) => s.name).join(', ')}），或传 action=list 查看全部可用 Skill。`,
      riskTier: 'T0',
      parameters: {
        type: 'object',
        properties: {
          action: { type: 'string', enum: ['list', 'load'] },
          name: { type: 'string', description: 'Skill 名称（当 action=load 时必填）' },
        },
        required: ['action'],
      },
      presentCall: (args) => ({
        label: '加载 GEO 运营 SOP',
        summary: args.action === 'list' ? '查看内置 GEO 运营 Skills' : `加载 SOP Skill：${String(args.name ?? '')}`,
        kind: 'read',
      }),
      presentResult: (_args, result) => ({
        label: 'GEO 运营 SOP',
        summary: result.ok ? '已加载标准作业 SOP' : `加载失败：${result.error ?? ''}`,
        kind: 'read',
      }),
      execute: async (args) => {
        if (args.action === 'list') {
          return {
            ok: true,
            data: {
              skills: BUILTIN_GEO_SKILLS.map((s) => ({ name: s.name, title: s.title, description: s.description })),
            },
          }
        }
        const skill = findBuiltinSkill(String(args.name ?? ''))
        if (!skill) {
          return {
            ok: false,
            data: null,
            error: `未找到 Skill：${String(args.name ?? '')}。可用：${BUILTIN_GEO_SKILLS.map((s) => s.name).join(', ')}`,
          }
        }
        return {
          ok: true,
          data: { name: skill.name, title: skill.title, sop: skill.sop },
        }
      },
    })
  },
}
