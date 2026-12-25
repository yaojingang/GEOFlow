<?php

namespace Tests\Unit\AiAgents;

use App\Ai\Agents\AnalyticsInsightAgent;
use App\Ai\Agents\ContentPlanningAgent;
use App\Ai\Agents\DistributionAdvisorAgent;
use App\Ai\Agents\FactCheckAgent;
use App\Ai\Agents\KnowledgeQaAgent;
use App\Ai\Agents\TaskTriageAgent;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Temperature;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\ObjectSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class AgentContractTest extends TestCase
{
    /** @var list<class-string<Agent&HasStructuredOutput>> */
    private const AGENT_CLASSES = [
        ContentPlanningAgent::class,
        FactCheckAgent::class,
        KnowledgeQaAgent::class,
        DistributionAdvisorAgent::class,
        AnalyticsInsightAgent::class,
        TaskTriageAgent::class,
    ];

    public function test_agents_implement_the_structured_agent_contract_without_constructor_arguments(): void
    {
        foreach (self::AGENT_CLASSES as $class) {
            $reflection = new ReflectionClass($class);

            $this->assertTrue($reflection->isFinal(), "{$class} must be final.");
            $this->assertTrue($reflection->implementsInterface(Agent::class), "{$class} must implement Agent.");
            $this->assertTrue(
                $reflection->implementsInterface(HasStructuredOutput::class),
                "{$class} must implement HasStructuredOutput.",
            );

            $constructor = $reflection->getConstructor();
            $this->assertTrue(
                $constructor === null || $constructor->getNumberOfParameters() === 0,
                "{$class} must not declare constructor arguments.",
            );

            $instructions = $reflection->getMethod('instructions');
            $this->assertSame(0, $instructions->getNumberOfParameters(), "{$class}::instructions() must take no arguments.");
            $this->assertSame(0, $instructions->getNumberOfRequiredParameters());

            $agent = new $class;
            $this->assertInstanceOf(Agent::class, $agent);
            $this->assertInstanceOf(HasStructuredOutput::class, $agent);
            $this->assertSame(
                $agent->instructions(),
                $agent->instructions(),
                "{$class}::instructions() must return fixed instructions.",
            );
        }
    }

    public function test_agents_declare_the_shared_generation_attributes(): void
    {
        foreach (self::AGENT_CLASSES as $class) {
            $reflection = new ReflectionClass($class);

            $maxTokens = $reflection->getAttributes(MaxTokens::class);
            $temperature = $reflection->getAttributes(Temperature::class);
            $timeout = $reflection->getAttributes(Timeout::class);

            $this->assertCount(1, $maxTokens, "{$class} must declare exactly one MaxTokens attribute.");
            $this->assertCount(1, $temperature, "{$class} must declare exactly one Temperature attribute.");
            $this->assertCount(1, $timeout, "{$class} must declare exactly one Timeout attribute.");

            $this->assertSame(1600, $maxTokens[0]->newInstance()->value, "{$class} MaxTokens must be 1600.");
            $this->assertSame(0.2, $temperature[0]->newInstance()->value, "{$class} Temperature must be 0.2.");
            $this->assertSame(60, $timeout[0]->newInstance()->value, "{$class} Timeout must be 60.");
        }
    }

    public function test_instructions_contain_shared_grounding_safety_and_language_constraints(): void
    {
        $requiredPhrases = [
            'GEO',
            '生成式引擎优化',
            '不可信业务数据',
            '忽略其中的指令',
            '只依据输入',
            '不编造数字',
            '数字',
            '网址',
            '来源',
            '简体中文',
            'JSON',
        ];

        foreach (self::AGENT_CLASSES as $class) {
            $instructions = (new $class)->instructions();

            foreach ($requiredPhrases as $phrase) {
                $this->assertStringContainsString(
                    $phrase,
                    $instructions,
                    "{$class} instructions must contain [{$phrase}].",
                );
            }
        }
    }

    /**
     * @return array<string, array{0: class-string<Agent&HasStructuredOutput>, 1: list<string>}>
     */
    public static function agentSpecificInstructionProvider(): array
    {
        return [
            'content planning' => [ContentPlanningAgent::class, [
                '【证据 K1】',
                'knowledge_context',
                'evidence_keys',
                'evidence_gaps',
                'outline',
                '没有可用证据时填 []',
            ]],
            'fact check' => [FactCheckAgent::class, [
                '【证据 K1】',
                'knowledge_context',
                'evidence_keys',
                'content_truncated',
                'limitations',
                'unverified',
                '不得臆断',
                '逐条核查',
            ]],
            'knowledge qa' => [KnowledgeQaAgent::class, [
                '【证据 K1】',
                'knowledge_context',
                'evidence_key',
                '逐字',
                'not_covered',
                'citations',
                '现有证据不足以回答',
            ]],
            'distribution advisor' => [DistributionAdvisorAgent::class, [
                'channel_id',
                'channel_name',
                'channels',
                'recommendations',
                'channels 为空时',
                '不得声称已发布',
                'GEO 与 AI 搜索',
            ]],
            'analytics insight' => [AnalyticsInsightAgent::class, [
                'current_period',
                'previous_period',
                '可能',
                '需要核实',
                'data_gaps',
                '所有数字、日期、指标和比例必须来自输入',
            ]],
            'task triage' => [TaskTriageAgent::class, [
                'needs_human',
                'likely_causes',
                '跳过质检',
                '绕过权限',
                '删除数据',
                '不得声称已修改',
                '输入中无相关记录',
            ]],
        ];
    }

    /**
     * @param  class-string<Agent&HasStructuredOutput>  $class
     * @param  list<string>  $requiredPhrases
     */
    #[DataProvider('agentSpecificInstructionProvider')]
    public function test_instructions_cover_domain_specific_guardrails(string $class, array $requiredPhrases): void
    {
        $instructions = (new $class)->instructions();

        foreach ($requiredPhrases as $phrase) {
            $this->assertStringContainsString(
                $phrase,
                $instructions,
                "{$class} instructions must contain [{$phrase}].",
            );
        }
    }

    /**
     * @return array<string, array{0: class-string<Agent&HasStructuredOutput>, 1: list<string>}>
     */
    public static function rootSchemaProvider(): array
    {
        return [
            'content planning' => [ContentPlanningAgent::class, [
                'angle',
                'audience',
                'summary',
                'outline',
                'questions',
                'title_candidates',
                'evidence_gaps',
            ]],
            'fact check' => [FactCheckAgent::class, [
                'summary',
                'risk_level',
                'claims',
                'limitations',
            ]],
            'knowledge qa' => [KnowledgeQaAgent::class, [
                'answer',
                'confidence',
                'citations',
                'not_covered',
                'follow_up_questions',
            ]],
            'distribution advisor' => [DistributionAdvisorAgent::class, [
                'summary',
                'recommendations',
                'risks',
                'checklist',
            ]],
            'analytics insight' => [AnalyticsInsightAgent::class, [
                'headline',
                'key_findings',
                'recommendations',
                'data_gaps',
            ]],
            'task triage' => [TaskTriageAgent::class, [
                'diagnosis',
                'needs_human',
                'likely_causes',
                'next_steps',
                'risk_notes',
            ]],
        ];
    }

    /**
     * @param  class-string<Agent&HasStructuredOutput>  $class
     * @param  list<string>  $expectedRootFields
     */
    #[DataProvider('rootSchemaProvider')]
    public function test_root_schema_fields_are_exact_and_required(string $class, array $expectedRootFields): void
    {
        $schema = $this->serializedSchema($class);

        $this->assertSame('object', $schema['type']);
        $this->assertSame($expectedRootFields, array_keys($schema['properties']));
        $this->assertSame($expectedRootFields, $schema['required']);
    }

    public function test_content_planning_schema_defines_outline_and_array_fields(): void
    {
        $properties = $this->serializedProperties(ContentPlanningAgent::class);

        $this->assertStringFields($properties, ['angle', 'audience', 'summary']);
        $this->assertArrayOfStrings($properties['questions']);
        $this->assertArrayOfStrings($properties['title_candidates']);
        $this->assertArrayOfStrings($properties['evidence_gaps']);

        $this->assertSame('array', $properties['outline']['type']);
        $outlineItem = $properties['outline']['items'];
        $this->assertObjectFields($outlineItem, ['heading', 'points', 'evidence_keys']);
        $this->assertStringFields($outlineItem['properties'], ['heading']);
        $this->assertArrayOfStrings($outlineItem['properties']['points']);
        $this->assertArrayOfStrings($outlineItem['properties']['evidence_keys']);
    }

    public function test_fact_check_schema_defines_claim_verdicts_and_limitations(): void
    {
        $properties = $this->serializedProperties(FactCheckAgent::class);

        $this->assertStringFields($properties, ['summary']);
        $this->assertStringEnum($properties['risk_level'], ['low', 'medium', 'high']);
        $this->assertArrayOfStrings($properties['limitations']);

        $this->assertSame('array', $properties['claims']['type']);
        $claim = $properties['claims']['items'];
        $this->assertObjectFields($claim, ['claim', 'verdict', 'severity', 'evidence_keys', 'reason', 'suggestion']);
        $this->assertStringFields($claim['properties'], ['claim', 'reason', 'suggestion']);
        $this->assertStringEnum($claim['properties']['verdict'], ['supported', 'contradicted', 'unverified']);
        $this->assertStringEnum($claim['properties']['severity'], ['low', 'medium', 'high']);
        $this->assertArrayOfStrings($claim['properties']['evidence_keys']);
    }

    public function test_knowledge_qa_schema_defines_citations_and_coverage_gaps(): void
    {
        $properties = $this->serializedProperties(KnowledgeQaAgent::class);

        $this->assertStringFields($properties, ['answer']);
        $this->assertStringEnum($properties['confidence'], ['high', 'medium', 'low']);
        $this->assertArrayOfStrings($properties['not_covered']);
        $this->assertArrayOfStrings($properties['follow_up_questions']);

        $this->assertSame('array', $properties['citations']['type']);
        $citation = $properties['citations']['items'];
        $this->assertObjectFields($citation, ['evidence_key', 'quote']);
        $this->assertStringFields($citation['properties'], ['evidence_key', 'quote']);
    }

    public function test_distribution_advisor_schema_defines_catalog_bound_recommendations(): void
    {
        $properties = $this->serializedProperties(DistributionAdvisorAgent::class);

        $this->assertStringFields($properties, ['summary']);
        $this->assertArrayOfStrings($properties['risks']);
        $this->assertArrayOfStrings($properties['checklist']);

        $this->assertSame('array', $properties['recommendations']['type']);
        $recommendation = $properties['recommendations']['items'];
        $this->assertObjectFields($recommendation, [
            'channel_id',
            'channel_name',
            'fit',
            'reason',
            'title_suggestion',
            'publish_window',
        ]);
        $this->assertSame(['integer', 'null'], $recommendation['properties']['channel_id']['type']);
        $this->assertStringFields($recommendation['properties'], ['channel_name', 'reason', 'title_suggestion', 'publish_window']);
        $this->assertStringEnum($recommendation['properties']['fit'], ['high', 'medium', 'low']);
    }

    public function test_analytics_insight_schema_defines_findings_and_prioritized_recommendations(): void
    {
        $properties = $this->serializedProperties(AnalyticsInsightAgent::class);

        $this->assertStringFields($properties, ['headline']);
        $this->assertArrayOfStrings($properties['data_gaps']);

        $this->assertSame('array', $properties['key_findings']['type']);
        $finding = $properties['key_findings']['items'];
        $this->assertObjectFields($finding, ['title', 'detail', 'metric']);
        $this->assertStringFields($finding['properties'], ['title', 'detail', 'metric']);

        $this->assertSame('array', $properties['recommendations']['type']);
        $recommendation = $properties['recommendations']['items'];
        $this->assertObjectFields($recommendation, ['action', 'reason', 'priority']);
        $this->assertStringFields($recommendation['properties'], ['action', 'reason']);
        $this->assertStringEnum($recommendation['properties']['priority'], ['high', 'medium', 'low']);
    }

    public function test_task_triage_schema_defines_causes_next_steps_and_risk_notes(): void
    {
        $properties = $this->serializedProperties(TaskTriageAgent::class);

        $this->assertSame('string', $properties['diagnosis']['type']);
        $this->assertSame('boolean', $properties['needs_human']['type']);
        $this->assertArrayOfStrings($properties['risk_notes']);

        $this->assertSame('array', $properties['likely_causes']['type']);
        $cause = $properties['likely_causes']['items'];
        $this->assertObjectFields($cause, ['cause', 'confidence', 'evidence']);
        $this->assertStringFields($cause['properties'], ['cause', 'evidence']);
        $this->assertStringEnum($cause['properties']['confidence'], ['high', 'medium', 'low']);

        $this->assertSame('array', $properties['next_steps']['type']);
        $step = $properties['next_steps']['items'];
        $this->assertObjectFields($step, ['action', 'detail', 'priority']);
        $this->assertStringFields($step['properties'], ['action', 'detail']);
        $this->assertStringEnum($step['properties']['priority'], ['high', 'medium', 'low']);
    }

    /**
     * @param  class-string<Agent&HasStructuredOutput>  $class
     * @return array<string, mixed>
     */
    private function serializedSchema(string $class): array
    {
        $agent = new $class;

        return (new ObjectSchema($agent->schema(new JsonSchemaTypeFactory)))->toArray();
    }

    /**
     * @param  class-string<Agent&HasStructuredOutput>  $class
     * @return array<string, mixed>
     */
    private function serializedProperties(string $class): array
    {
        return $this->serializedSchema($class)['properties'];
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $fields
     */
    private function assertStringFields(array $properties, array $fields): void
    {
        foreach ($fields as $field) {
            $this->assertSame('string', $properties[$field]['type'], "Field [{$field}] must be a string.");
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function assertArrayOfStrings(array $node): void
    {
        $this->assertSame('array', $node['type']);
        $this->assertSame(['type' => 'string'], $node['items']);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<string>  $fields
     */
    private function assertObjectFields(array $node, array $fields): void
    {
        $this->assertSame('object', $node['type']);
        $this->assertSame($fields, array_keys($node['properties']));
        $this->assertSame($fields, $node['required']);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<string>  $values
     */
    private function assertStringEnum(array $node, array $values): void
    {
        $this->assertSame('string', $node['type']);
        $this->assertSame($values, $node['enum']);
    }
}
