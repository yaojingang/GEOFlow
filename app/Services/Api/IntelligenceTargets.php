<?php

namespace App\Services\Api;

use App\Models\Admin;
use App\Models\AiButlerInteraction;
use App\Models\AiSourceProvider;
use App\Models\EnterpriseKnowledgeProject;
use App\Models\EnterpriseKnowledgeRevision;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseRevision;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeFactGenerationRun;
use App\Models\KnowledgeFactLibrary;
use App\Models\KnowledgeFactLibraryRevision;
use App\Models\KnowledgeFactValue;
use App\Models\KnowledgeMediaAsset;
use App\Models\Prompt;
use App\Services\Admin\AdminAiModelAccessResolver;
use App\Services\AiWorkspace\AiConversationRepository;
use App\Services\GeoFlow\PromptTestService;
use Illuminate\Support\Facades\Gate;

final class IntelligenceTargets
{
    public function snapshot(Admin $actor, array $args, bool $lock): array
    {
        $target = $args['target'];
        $name = $args['spec']['name'];
        $snapshot = [$actor->ai_config_access_version];
        $take = static function ($query, $id) use ($lock, &$snapshot) {
            $record = $query->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
            $snapshot[] = hash('sha256', serialize($record->getRawOriginal()));

            return $record;
        };
        if (isset($target['conversation'])) {
            $conversation = app(AiConversationRepository::class)->findForAdmin($actor, $target['conversation']);
            $take($conversation->newQuery()->where('participant_id', $actor->id)->where('participant_type', $actor->getMorphClass())->whereNull('archived_at'), $conversation->id);
            if (isset($target['interaction'])) {
                $interaction = $take(AiButlerInteraction::query()->where('conversation_id', $conversation->id), $target['interaction']);
                abort_unless((int) $interaction->admin_id === (int) $actor->id, 403);
            }
            if (isset($args['query']['project_id'])) {
                $id = filter_var($args['query']['project_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                abort_unless($id && app(AccountTaskPolicy::class)->scope($actor, $id, $lock)->selectedProjectId() === $id, 403);
            }
        }
        if (isset($target['modelId'])) {
            $model = $take(app(AdminAiModelAccessResolver::class)->managementQuery($actor), $target['modelId']);
            Gate::forUser($actor)->authorize(match ($name) {
                'ai-models.test' => 'test', 'ai-models.delete' => 'delete', default => 'update',
            }, $model);
        }
        if (isset($target['providerId'])) {
            $take(AiSourceProvider::query(), $target['providerId']);
        }
        if (isset($target['promptId'])) {
            $take(Prompt::query(), $target['promptId']);
            if (isset($target['runId'])) {
                app(PromptTestService::class)->find($actor, (int) $target['promptId'], $target['runId']);
            }
        }
        if (isset($target['projectId'])) {
            $take(EnterpriseKnowledgeProject::query(), $target['projectId']);
            if (isset($target['revisionId'])) {
                $take(EnterpriseKnowledgeRevision::where('enterprise_knowledge_project_id', $target['projectId']), $target['revisionId']);
            }
        }
        if (! isset($target['knowledgeBaseId'])) {
            return $snapshot;
        }
        $base = $take(KnowledgeBase::query(), $target['knowledgeBaseId']);
        abort_if($base->isSystemManaged() && ! $actor->canManageProtectedWorkflows(), 403);
        if (isset($target['mediaAsset'])) {
            $take(KnowledgeMediaAsset::where('knowledge_base_id', $base->id), $target['mediaAsset']);
        }
        if ($name === 'knowledge-bases.revisions.restore') {
            $take(KnowledgeBaseRevision::where('knowledge_base_id', $base->id), $target['revisionId']);
        }
        if (str_starts_with($name, 'knowledge-bases.fact')) {
            $library = KnowledgeFactLibrary::where('knowledge_base_id', $base->id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
            $snapshot[] = [$library?->id, $library?->working_version, $library?->active_revision_id];
            foreach (['factId' => KnowledgeFact::class, 'revisionId' => KnowledgeFactLibraryRevision::class, 'runId' => KnowledgeFactGenerationRun::class] as $key => $model) {
                if (isset($target[$key])) {
                    $take($model::where('library_id', $library?->id), $target[$key]);
                }
            }
            if (isset($target['valueId'])) {
                $take(KnowledgeFactValue::whereHas('fact', fn ($q) => $q->where('library_id', $library?->id)), $target['valueId']);
            }
        }

        return $snapshot;
    }
}
