<?php

use App\Ai\Agents\AdminHelpAssistant;
use App\Ai\Agents\MarkdownContentWriterAgent;
use App\Ai\Agents\PromptDiagnosticAgent;
use App\Ai\Agents\TaskCreationAssistant;
use App\Contracts\Outbound\HostResolver;
use App\Models\AiButlerInteraction;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Services\AiWorkspace\AiConversationRepository;
use App\Services\AiWorkspace\SystemKnowledgeBaseManager;
use App\Services\AiWorkspace\SystemKnowledgeMediaManager;
use App\Services\AiWorkspace\TaskCreationFlow;
use App\Support\Api\ContentCatalog;
use App\Support\Api\IntelligenceCatalog;
use App\Support\GeoFlow\PromptTestDiagnosticResult;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakeHostResolver;

final class AccountIntelligenceFixture
{
    public static function isolate(): void
    {
        Http::preventStrayRequests();
        app()->singleton(HostResolver::class, FakeHostResolver::class);
        Http::fake(['https://ai.test/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'OK']]]]), 'https://open.feedcoopapi.com/search_api/web_search' => Http::response(['LogId' => 'fixture', 'Result' => ['WebResults' => [['Title' => 'Local', 'Url' => 'https://example.test', 'Snippet' => 'Fixture', 'Summary' => 'Result']]]])]);
        AdminHelpAssistant::fake(['workspace ready'])->preventStrayPrompts();
        config(['ai-workspace.require_verified_model' => false, 'ai-workspace.runtime_enabled' => true]);
        TaskCreationAssistant::fake([['intent' => 'collect', 'reply' => 'Task draft', 'draft' => app(TaskCreationFlow::class)->emptyDraft()['data']]])->preventStrayPrompts();
        config(['queue.connections.redis' => config('queue.connections.database')]);
        MarkdownContentWriterAgent::fake(['文章正文'])->preventStrayPrompts();
        PromptDiagnosticAgent::fake([self::diagnosticResult()])->preventStrayPrompts();
    }

    public static function seed(array $actors): array
    {
        $routes = [];
        foreach (ContentCatalog::definitions() as $op => $spec) {
            if (! isset(IntelligenceCatalog::ROUTES[$spec['name']])) {
                continue;
            }
            $route = ContentCatalog::route($spec);
            $routes[substr($op, 8)] = [$spec['method'], '/'.$route->uri(), $route->parameterNames(), $route->gatherMiddleware()];
        }
        $system = app(SystemKnowledgeBaseManager::class)->sync()['knowledge_base'];
        $text = 'GEO 公司成立于 2020 年。';
        $hash = hash('sha256', $text);
        $base = KnowledgeBase::create(['name' => 'C evidence', 'content' => $text, 'chunk_sync_status' => 'ready', 'chunk_source_hash' => $hash, 'risk_level' => 'low', 'review_status' => 'reviewed']);
        $chunk = KnowledgeChunk::create(['knowledge_base_id' => $base->id, 'chunk_index' => 0, 'content' => $text, 'source_hash' => $hash, 'content_hash' => $hash]);
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $file = UploadedFile::fake()->createWithContent('sample.png', $image);
        $asset = app(SystemKnowledgeMediaManager::class)->replace($system, collect($actors)->first(fn ($a) => $a->isSuperAdmin()), $file, ['asset_key' => 'task.sample', 'section_key' => '任务创建', 'route_name' => 'admin.tasks.create', 'title' => 'Task', 'alt_text' => 'Task']);
        $people = [];
        foreach ($actors as $actor) {
            $chat = app(AiConversationRepository::class)->create($actor, 'Private '.$actor->username);
            $cards = [];
            foreach (['approval', 'protected_action'] as $kind) {
                $card = AiButlerInteraction::create(['id' => (string) Str::uuid(), 'conversation_id' => $chat->id, 'admin_id' => $actor->id, 'kind' => $kind, 'status' => 'pending', 'title' => 'Review', 'action_name' => 'create_api_token', 'payload' => [], 'expires_at' => now()->addHour()]);
                $cards[$kind] = $card->id;
            }
            $people[$actor->username] = ['conversation' => $chat->id] + $cards;
        }

        return ['asset' => $asset->id, 'routes' => $routes, 'system' => $system->id, 'revision' => $system->revisions()->firstOrFail()->id, 'base' => $base->id, 'chunk' => $chunk->id, 'people' => $people];
    }

    private static function diagnosticResult(): array
    {
        $criteria = [];
        foreach (array_merge(...array_values(PromptTestDiagnosticResult::DIMENSIONS)) as $id) {
            $criteria[] = ['id' => $id, 'level' => 3, 'status' => 'observed', 'quote' => '文章正文', 'scope' => '', 'reason' => '可核验的正文依据'];
        }

        return ['criteria' => $criteria, 'suggestions' => [[
            'dimension' => 'geo', 'priority' => 'high', 'problem' => '来源说明不足', 'article_quote' => '文章正文',
            'article_scope' => '', 'segment_id' => 'p1', 'prompt_quote' => '请写事实', 'action' => 'replace',
            'replacement' => '请写事实并引用知识库来源', 'reason' => '让依据可追溯', 'expected_improvement' => '便于核验', 'needed_evidence' => '',
        ]]];
    }
}
