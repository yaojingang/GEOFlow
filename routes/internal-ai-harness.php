<?php

use App\Http\Controllers\Internal\HarnessInternalController;
use Illuminate\Support\Facades\Route;

Route::prefix('internal/ai-harness')
    ->name('internal.ai-harness.')
    ->middleware(['harness.internal'])
    ->group(function (): void {
        Route::get('/sessions', [HarnessInternalController::class, 'listSessions'])
            ->name('sessions.index');
        Route::get('/sessions/{conversationId}', [HarnessInternalController::class, 'loadSession'])
            ->where('conversationId', '[A-Za-z0-9\-_]+')
            ->name('sessions.show');
        Route::get('/sessions/{conversationId}/revision', [HarnessInternalController::class, 'readRevision'])
            ->where('conversationId', '[A-Za-z0-9\-_]+')
            ->name('sessions.revision');
        Route::post('/sessions/{conversationId}/events', [HarnessInternalController::class, 'appendEvents'])
            ->where('conversationId', '[A-Za-z0-9\-_]+')
            ->name('sessions.events.append');
        Route::post('/sessions/{conversationId}/repair', [HarnessInternalController::class, 'repairSession'])
            ->where('conversationId', '[A-Za-z0-9\-_]+')
            ->name('sessions.repair');

        Route::post('/llm/stream', [HarnessInternalController::class, 'streamLlm'])
            ->name('llm.stream');
        Route::post('/capabilities/invoke', [HarnessInternalController::class, 'invokeCapability'])
            ->name('capabilities.invoke');
        Route::post('/sandbox/read', [HarnessInternalController::class, 'readSandboxBinding'])
            ->name('sandbox.read');
        Route::post('/interactions', [HarnessInternalController::class, 'createInteraction'])
            ->name('interactions.store');
    });
