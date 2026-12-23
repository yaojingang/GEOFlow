<?php

namespace App\Services\GeoFlow;

use App\Jobs\GenerateEnterpriseKnowledgeDraftJob;
use App\Support\GeoFlow\TaskQueueLane;

class EnterpriseKnowledgeDraftRecoveryDispatcher
{
    public function dispatch(int $projectId): void
    {
        GenerateEnterpriseKnowledgeDraftJob::dispatch($projectId)->onQueue(TaskQueueLane::queueFor(TaskQueueLane::GENERATION));
    }
}
