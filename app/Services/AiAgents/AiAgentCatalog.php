<?php

namespace App\Services\AiAgents;

use App\Ai\Agents\AnalyticsInsightAgent;
use App\Ai\Agents\ContentPlanningAgent;
use App\Ai\Agents\DistributionAdvisorAgent;
use App\Ai\Agents\FactCheckAgent;
use App\Ai\Agents\KnowledgeQaAgent;
use App\Ai\Agents\TaskTriageAgent;
use App\Models\Admin;

/**
 * 后台 AI 智能体试用页的静态目录。
 *
 * 只描述智能体元数据、权限和表单字段，不查询数据库；页面选项与模型可用性由控制器解析。
 */
final class AiAgentCatalog
{
    /**
     * 智能体定义，顺序即页面展示顺序。
     *
     * @var array<string, array{
     *     key:string,
     *     source_id:int,
     *     icon:string,
     *     category:string,
     *     permission:'admin'|'super_admin',
     *     agent:class-string,
     *     result_keys:list<string>,
     *     fields:list<array{name:string,type:string,required:bool,source:?string,options:?list<int>,maxlength:?int,default:mixed}>
     * }>
     */
    private const AGENTS = [
        'content-planner' => [
            'key' => 'content-planner',
            'source_id' => 1,
            'icon' => 'lightbulb',
            'category' => 'content',
            'permission' => 'admin',
            'agent' => ContentPlanningAgent::class,
            'result_keys' => ['angle', 'audience', 'summary', 'outline', 'questions', 'title_candidates', 'evidence_gaps'],
            'fields' => [
                ['name' => 'topic', 'type' => 'text', 'required' => true, 'source' => null, 'options' => null, 'maxlength' => 200, 'default' => null],
                ['name' => 'keyword', 'type' => 'text', 'required' => false, 'source' => null, 'options' => null, 'maxlength' => 200, 'default' => null],
                ['name' => 'knowledge_base_id', 'type' => 'select', 'required' => false, 'source' => 'knowledge_bases', 'options' => null, 'maxlength' => null, 'default' => null],
            ],
        ],
        'fact-checker' => [
            'key' => 'fact-checker',
            'source_id' => 2,
            'icon' => 'shield-check',
            'category' => 'quality',
            'permission' => 'admin',
            'agent' => FactCheckAgent::class,
            'result_keys' => ['summary', 'risk_level', 'claims', 'limitations'],
            'fields' => [
                ['name' => 'article_id', 'type' => 'select', 'required' => true, 'source' => 'articles', 'options' => null, 'maxlength' => null, 'default' => null],
                ['name' => 'knowledge_base_id', 'type' => 'select', 'required' => false, 'source' => 'knowledge_bases', 'options' => null, 'maxlength' => null, 'default' => null],
            ],
        ],
        'knowledge-qa' => [
            'key' => 'knowledge-qa',
            'source_id' => 3,
            'icon' => 'messages-square',
            'category' => 'knowledge',
            'permission' => 'admin',
            'agent' => KnowledgeQaAgent::class,
            'result_keys' => ['answer', 'confidence', 'citations', 'not_covered', 'follow_up_questions'],
            'fields' => [
                ['name' => 'knowledge_base_id', 'type' => 'select', 'required' => true, 'source' => 'knowledge_bases', 'options' => null, 'maxlength' => null, 'default' => null],
                ['name' => 'question', 'type' => 'textarea', 'required' => true, 'source' => null, 'options' => null, 'maxlength' => 1000, 'default' => null],
            ],
        ],
        'distribution-advisor' => [
            'key' => 'distribution-advisor',
            'source_id' => 4,
            'icon' => 'radio-tower',
            'category' => 'distribution',
            'permission' => 'super_admin',
            'agent' => DistributionAdvisorAgent::class,
            'result_keys' => ['summary', 'recommendations', 'risks', 'checklist'],
            'fields' => [
                ['name' => 'article_id', 'type' => 'select', 'required' => true, 'source' => 'articles', 'options' => null, 'maxlength' => null, 'default' => null],
            ],
        ],
        'analytics-insight' => [
            'key' => 'analytics-insight',
            'source_id' => 5,
            'icon' => 'chart-no-axes-combined',
            'category' => 'analytics',
            'permission' => 'admin',
            'agent' => AnalyticsInsightAgent::class,
            'result_keys' => ['headline', 'key_findings', 'recommendations', 'data_gaps'],
            'fields' => [
                ['name' => 'days', 'type' => 'select', 'required' => true, 'source' => null, 'options' => [7, 14, 30, 90], 'maxlength' => null, 'default' => 7],
            ],
        ],
        'task-triage' => [
            'key' => 'task-triage',
            'source_id' => 6,
            'icon' => 'stethoscope',
            'category' => 'operations',
            'permission' => 'admin',
            'agent' => TaskTriageAgent::class,
            'result_keys' => ['diagnosis', 'needs_human', 'likely_causes', 'next_steps', 'risk_notes'],
            'fields' => [
                ['name' => 'task_id', 'type' => 'select', 'required' => true, 'source' => 'tasks', 'options' => null, 'maxlength' => null, 'default' => null],
            ],
        ],
    ];

    /**
     * @return list<array{
     *     key:string,
     *     source_id:int,
     *     icon:string,
     *     category:string,
     *     permission:'admin'|'super_admin',
     *     agent:class-string,
     *     result_keys:list<string>,
     *     fields:list<array{name:string,type:string,required:bool,source:?string,options:?list<int>,maxlength:?int,default:mixed}>
     * }>
     */
    public function all(): array
    {
        return array_values(self::AGENTS);
    }

    /**
     * @return array{
     *     key:string,
     *     source_id:int,
     *     icon:string,
     *     category:string,
     *     permission:'admin'|'super_admin',
     *     agent:class-string,
     *     result_keys:list<string>,
     *     fields:list<array{name:string,type:string,required:bool,source:?string,options:?list<int>,maxlength:?int,default:mixed}>
     * }|null
     */
    public function find(string $key): ?array
    {
        return self::AGENTS[$key] ?? null;
    }

    /**
     * 普通管理员可使用全部 admin 级智能体；包含受保护工作流的智能体仅超级管理员可用。
     *
     * @param  array<string, mixed>  $definition
     */
    public function allows(Admin $admin, array $definition): bool
    {
        return ($definition['permission'] ?? 'super_admin') === 'admin'
            || $admin->canManageProtectedWorkflows();
    }
}
