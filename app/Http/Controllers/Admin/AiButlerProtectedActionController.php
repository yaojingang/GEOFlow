<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AiButlerInteraction;
use App\Services\AiWorkspace\AiConversationRepository;
use App\Services\AiWorkspace\Harness\AiButlerProtectedActionVault;
use App\Services\AiWorkspace\Harness\HarnessRuntimeClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * T3 零入模受保护安全验证卡直传控制器。
 */
final class AiButlerProtectedActionController extends Controller
{
    public function __construct(
        private readonly AiConversationRepository $conversations,
        private readonly AiButlerProtectedActionVault $vault,
        private readonly HarnessRuntimeClient $harnessClient,
    ) {}

    public function execute(Request $request, string $conversation, string $interaction): JsonResponse
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');
        $model = $this->conversations->findForAdmin($admin, $conversation);

        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'confirmation' => ['nullable', 'string', 'max:255'],
            'new_password' => ['nullable', 'string', 'min:8', 'max:255'],
            'token_name' => ['nullable', 'string', 'max:120'],
            'scopes' => ['nullable', 'array'],
            'value' => ['nullable', 'string', 'max:20000'],
        ]);

        // Atomic row lock prevents concurrent double-execution of T3 protected actions
        [$record, $result] = DB::transaction(function () use ($admin, $model, $interaction, $validated): array {
            $locked = AiButlerInteraction::query()
                ->whereKey($interaction)
                ->where('conversation_id', (string) $model->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless((int) $locked->admin_id === (int) $admin->getKey(), 403);
            abort_unless($locked->kind === AiButlerInteraction::KIND_PROTECTED_ACTION, 422, '目标交互不是受保护安全操作。');
            if ($locked->status !== AiButlerInteraction::STATUS_PENDING) {
                abort(409, '该安全验证卡已被处理，请勿重复提交。');
            }
            if ($locked->isExpired()) {
                $locked->forceFill(['status' => AiButlerInteraction::STATUS_EXPIRED])->save();
                abort(410, '该安全验证卡已过期，请重新发起指令。');
            }

            $vaultResult = $this->vault->execute($admin, $locked, $validated);

            // Persist ONLY the redacted receipt — zero plaintext secrets ever stored or sent to Harness
            $locked->forceFill([
                'status' => AiButlerInteraction::STATUS_APPROVED,
                'decision_payload' => $vaultResult['harness_receipt'],
                'resolved_at' => now(),
            ])->save();

            return [$locked, $vaultResult];
        });

        // Keep session auth_version in sync if password was rotated
        if (($result['harness_receipt']['action'] ?? null) === 'change_admin_password') {
            $request->session()->put(Admin::AUTH_VERSION_SESSION_KEY, (int) $admin->fresh()->auth_version);
        }

        $woken = $this->harnessClient->isConfigured()
            ? $this->harnessClient->resolveInteraction(
                (string) $model->id,
                (string) $record->id,
                'approved',
                $result['harness_receipt'],
            )
            : false;

        $request->attributes->set('admin_activity_action', 'butler.protected_action.execute');
        $request->attributes->set('admin_activity_details', [
            'conversation_id' => $model->id,
            'interaction_id' => $record->id,
            'action' => $result['harness_receipt']['action'] ?? null,
            'woken' => $woken,
        ]);

        return response()->json([
            'data' => [
                ...$result['browser_response'],
                'woken' => $woken,
            ],
        ])->header('Cache-Control', 'no-store, private');
    }
}
