<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AiWorkspace\RenameConversationRequest;
use App\Http\Requests\Admin\AiWorkspace\SendMessageRequest;
use App\Http\Requests\Admin\AiWorkspace\StoreConversationRequest;
use App\Models\Admin;
use App\Models\AiConversationMessage;
use App\Services\AiWorkspace\AdminHelpAnswerStream;
use App\Services\AiWorkspace\AiConversationRepository;
use App\Services\AiWorkspace\Harness\AiButlerAttachmentService;
use App\Services\AiWorkspace\Harness\AiButlerInteractionService;
use App\Services\AiWorkspace\Harness\HarnessButlerAnswerStream;
use App\Services\AiWorkspace\Harness\HarnessRuntimeClient;
use App\Services\AiWorkspace\TaskCreationAnswerStream;
use App\Services\AiWorkspace\TaskCreationCatalog;
use App\Services\AiWorkspace\TaskCreationFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AiWorkspaceApiController extends Controller
{
    public function __construct(
        private readonly AiConversationRepository $conversations,
        private readonly AdminHelpAnswerStream $answers,
        private readonly TaskCreationFlow $taskFlow,
        private readonly TaskCreationCatalog $taskCatalog,
        private readonly TaskCreationAnswerStream $taskAnswers,
        private readonly HarnessRuntimeClient $harnessClient,
        private readonly HarnessButlerAnswerStream $harnessAnswers,
        private readonly AiButlerInteractionService $interactions,
        private readonly AiButlerAttachmentService $attachments,
    ) {}

    public function conversations(Request $request): JsonResponse
    {
        $items = $this->conversations->listForAdmin($this->admin($request))->map(static fn ($conversation): array => [
            'id' => (string) $conversation->id,
            'title' => (string) $conversation->title,
            'updated_at' => $conversation->updated_at?->toISOString(),
        ])->all();

        return response()->json(['data' => $items]);
    }

    public function storeConversation(StoreConversationRequest $request): JsonResponse
    {
        $conversation = $this->conversations->create($this->admin($request), $request->validated('title'));
        $this->audit($request, 'conversation.create', ['conversation_id' => $conversation->id]);

        return response()->json(['data' => [
            'id' => (string) $conversation->id,
            'title' => (string) $conversation->title,
            'updated_at' => $conversation->updated_at?->toISOString(),
        ]], 201);
    }

    public function showConversation(Request $request, string $conversation): JsonResponse
    {
        $model = $this->conversations->findForAdmin($this->admin($request), $conversation);
        $pageSize = 100;
        $messageQuery = AiConversationMessage::query()->where('conversation_id', $model->id);
        $before = trim((string) $request->query('before', ''));
        if ($before !== '') {
            abort_if(mb_strlen($before) > 36, 422, 'Invalid conversation history cursor.');
            $cursor = AiConversationMessage::query()
                ->where('conversation_id', $model->id)
                ->whereKey($before)
                ->firstOrFail();
            $messageQuery->where(function ($query) use ($cursor): void {
                $query->where('created_at', '<', $cursor->created_at)
                    ->orWhere(function ($query) use ($cursor): void {
                        $query->where('created_at', $cursor->created_at)->where('id', '<', $cursor->id);
                    });
            });
        }

        $messagePage = $messageQuery
            ->select(['id', 'conversation_id', 'role', 'content', 'meta', 'created_at'])
            ->latest('created_at')
            ->latest('id')
            ->limit($pageSize + 1)
            ->get();
        $hasMoreMessages = $messagePage->count() > $pageSize;
        $messagePage = $messagePage->take($pageSize);

        return response()->json(['data' => [
            'id' => (string) $model->id,
            'title' => (string) $model->title,
            'messages' => $messagePage->reverse()->values()->map(static fn (AiConversationMessage $message): array => [
                'id' => (string) $message->id,
                'role' => (string) $message->role,
                'content' => (string) $message->content,
                'meta' => $message->meta ?? [],
                'created_at' => $message->created_at?->toISOString(),
            ])->all(),
            'task_card' => is_array($model->task_draft)
                ? $this->taskFlow->card($model->task_draft, $this->taskCatalog->forAdmin($this->admin($request)))
                : null,
            'pending_interactions' => $this->interactions->pendingForConversation($this->admin($request), (string) $model->id),
            'message_page' => [
                'has_more' => $hasMoreMessages,
                'next_cursor' => $hasMoreMessages ? (string) $messagePage->last()?->id : null,
            ],
        ]]);
    }

    public function archiveConversation(Request $request, string $conversation): JsonResponse
    {
        $model = $this->conversations->archive($this->admin($request), $conversation);
        $this->audit($request, 'conversation.archive', ['conversation_id' => $model->id]);

        return response()->json(['data' => ['id' => (string) $model->id, 'archived' => true]]);
    }

    public function renameConversation(RenameConversationRequest $request, string $conversation): JsonResponse
    {
        $model = $this->conversations->rename(
            $this->admin($request),
            $conversation,
            (string) $request->validated('title'),
        );
        $this->audit($request, 'conversation.rename', ['conversation_id' => $model->id]);

        return response()->json(['data' => [
            'id' => (string) $model->id,
            'title' => (string) $model->title,
            'updated_at' => $model->updated_at?->toISOString(),
        ]]);
    }

    public function sendMessage(SendMessageRequest $request, string $conversation): StreamedResponse
    {
        $admin = $this->admin($request);
        $model = $this->conversations->findForAdmin($admin, $conversation);
        $this->audit($request, 'message.ask', ['conversation_id' => $model->id]);

        $prompt = (string) $request->validated('prompt');
        if ($this->taskFlow->handles($model, $prompt, $request->validated())) {
            return $this->taskAnswers->respond($admin, $model, $prompt, $request->validated());
        }

        if ($this->harnessClient->isConfigured()) {
            $activeProjectId = $request->session()->get('admin_active_project_id');
            // 释放 PHP Session 文件锁，避免 SSE 长连接期间阻塞同一管理员的其他并发请求
            $request->session()->save();

            return $this->harnessAnswers->respond(
                $admin,
                $model,
                $prompt,
                is_numeric($activeProjectId) ? (int) $activeProjectId : null,
            );
        }

        return $this->answers->respond($admin, $model, $prompt);
    }

    public function resolveInteraction(Request $request, string $conversation, string $interaction): JsonResponse
    {
        $admin = $this->admin($request);
        $model = $this->conversations->findForAdmin($admin, $conversation);
        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approve,approved,reject,rejected,cancel,answer,answered'],
            'payload' => ['nullable', 'array'],
        ]);

        $resolved = $this->interactions->resolveForAdmin(
            $admin,
            (string) $model->id,
            $interaction,
            (string) $validated['decision'],
            is_array($validated['payload'] ?? null) ? $validated['payload'] : [],
        );

        $woken = $this->harnessClient->isConfigured()
            ? $this->harnessClient->resolveInteraction(
                (string) $model->id,
                (string) $resolved['interaction']->id,
                $resolved['decision'],
                is_array($validated['payload'] ?? null) ? $validated['payload'] : [],
            )
            : false;

        $this->audit($request, 'interaction.resolve', [
            'conversation_id' => $model->id,
            'interaction_id' => $resolved['interaction']->id,
            'decision' => $resolved['decision'],
            'woken' => $woken,
        ]);

        return response()->json([
            'data' => [
                'id' => (string) $resolved['interaction']->id,
                'status' => (string) $resolved['interaction']->status,
                'woken' => $woken,
                'requires_resume' => ! $woken,
            ],
        ]);
    }

    public function uploadAttachment(Request $request, string $conversation): JsonResponse
    {
        $admin = $this->admin($request);
        $model = $this->conversations->findForAdmin($admin, $conversation);
        $request->validate([
            'file' => ['required', 'file', 'max:20480'],
        ]);

        $file = $request->file('file');
        abort_if($file === null, 422, 'Missing uploaded file.');

        $attachment = $this->attachments->storeInbound($admin, $model, $file);
        $this->audit($request, 'attachment.upload', [
            'conversation_id' => $model->id,
            'attachment_id' => $attachment->id,
            'size_bytes' => $attachment->size_bytes,
        ]);

        return response()->json([
            'data' => [
                'id' => (string) $attachment->id,
                'filename' => (string) $attachment->original_name,
                'mime_type' => (string) $attachment->mime_type,
                'size_bytes' => (int) $attachment->size_bytes,
                'expires_at' => $attachment->expires_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function downloadAttachment(Request $request, string $attachment): BinaryFileResponse
    {
        $admin = $this->admin($request);
        $record = $this->attachments->findAuthorized($admin, $attachment);
        $path = $this->attachments->absolutePath($record);
        abort_unless(is_file($path), 404, '文件不存在或已过期。');

        return response()->download($path, $record->original_name, [
            'Content-Type' => $record->mime_type,
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function steerConversation(Request $request, string $conversation): JsonResponse
    {
        $admin = $this->admin($request);
        $model = $this->conversations->findForAdmin($admin, $conversation);
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
        ]);

        $delivered = $this->harnessClient->isConfigured()
            ? $this->harnessClient->steer((string) $model->id, (string) $validated['message'])
            : false;

        return response()->json([
            'data' => [
                'delivered' => $delivered,
            ],
        ]);
    }

    private function admin(Request $request): Admin
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');

        return $admin;
    }

    /** @param array<string, mixed> $details */
    private function audit(Request $request, string $action, array $details): void
    {
        $request->attributes->set('admin_activity_action', $action);
        $request->attributes->set('admin_activity_details', $details);
    }
}
