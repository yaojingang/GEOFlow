<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Exceptions\ArticleAiQualityGateException;
use App\Exceptions\ArticleRiskGateException;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\AiQualityAuditEvent;
use App\Models\Article;
use App\Models\ArticleAiOptimizationRun;
use App\Models\ArticleAiQualityCheck;
use App\Models\ArticleAiQualityRelease;
use App\Models\Author;
use App\Models\Category;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\DistributionChannel;
use App\Models\HostedSiteArticleAssignment;
use App\Models\HostedSiteProfile;
use App\Models\KnowledgeBase;
use App\Models\Prompt;
use App\Models\SensitiveWord;
use App\Models\Task;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectService;
use App\Services\AiWorkspace\Harness\Phase2ContentCapabilities;
use App\Services\AiWorkspace\Harness\Phase3DistributionSiteCapabilities;
use App\Services\CitySubsites\ChinaRegionImportService;
use App\Services\CitySubsites\CitySubsiteManagerService;
use App\Services\GeoFlow\ArticleAiQualityGate;
use App\Services\GeoFlow\ArticleAiQualityInspectionService;
use App\Services\GeoFlow\ArticleAiQualityPolicyResolver;
use App\Services\GeoFlow\ArticleAiQualityReleaseLedger;
use App\Services\GeoFlow\ArticleAiQualityReleaseService;
use App\Services\GeoFlow\ArticleAiQualitySampleBuilder;
use App\Services\GeoFlow\ArticleAiQualityScorer;
use App\Services\GeoFlow\ArticleAiQualityVersionPolicy;
use App\Services\GeoFlow\ArticlePublicationEligibilityService;
use App\Services\GeoFlow\ArticlePublicationExitMatrix;
use App\Services\GeoFlow\ArticleRiskScanner;
use App\Services\GeoFlow\ArticleWorkflowTransitionService;
use App\Services\GeoFlow\TaskLifecycleService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** 覆盖“质检完、手工编辑后仍然发不出去”的各个成因，以及人工出口不能被自动发布借用。 */
class ArticleQualityPublishFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_saving_an_untouched_article_with_browser_line_endings_keeps_the_passed_result_and_approval(): void
    {
        $admin = $this->admin();
        $article = $this->article(['content' => "第一段正文。\n\n第二段正文。"], ['need_review' => 1]);
        $this->approve($article, $admin);
        $check = $this->check($article, ['decision' => 'passed', 'score' => 96]);

        $this->save($admin, $article, ['content' => "第一段正文。\r\n\r\n第二段正文。", 'status' => 'published'])
            ->assertSessionHasNoErrors();

        $this->assertSame('published', $article->fresh()->status);
        $this->assertSame("第一段正文。\n\n第二段正文。", $article->fresh()->content);
        $this->assertSame('completed', $check->fresh()->status);
        $this->assertSame(1, $article->aiQualityChecks()->count());
    }

    public function test_whitespace_only_edits_do_not_restart_inspection_or_review(): void
    {
        $admin = $this->admin();
        $article = $this->article(['content' => '第一段正文。 第二段正文。'], ['need_review' => 1]);
        $this->approve($article, $admin);
        $check = $this->check($article, ['decision' => 'passed', 'score' => 96]);

        $this->save($admin, $article, ['content' => "第一段正文。\n\n第二段正文。", 'status' => 'published'])
            ->assertSessionHasNoErrors();

        $this->assertSame("第一段正文。\n\n第二段正文。", $article->fresh()->content);
        $this->assertSame('published', $article->fresh()->status);
        $this->assertSame('completed', $check->fresh()->status);
    }

    public function test_saving_an_article_without_a_summary_is_not_treated_as_an_edit(): void
    {
        $admin = $this->admin();
        $article = $this->article(['excerpt' => null]);
        $check = $this->check($article, ['decision' => 'passed', 'score' => 96]);

        $this->save($admin, $article, ['excerpt' => '', 'status' => 'published'])->assertSessionHasNoErrors();

        $this->assertSame('published', $article->fresh()->status);
        $this->assertSame('completed', $check->fresh()->status);
    }

    public function test_compatibility_characters_that_change_a_number_are_a_material_edit(): void
    {
        $admin = $this->admin();
        $article = $this->article(['content' => '面积为 10² 平方米。']);
        $this->check($article, ['decision' => 'passed', 'score' => 96]);
        $version = (int) $article->fresh()->ai_quality_policy_version;

        $this->save($admin, $article, ['content' => '面积为 102 平方米。'])->assertSessionHasNoErrors();

        $this->assertSame($version + 1, (int) $article->fresh()->ai_quality_policy_version);
        $this->assertSame('stale', $article->aiQualityChecks()->oldest('id')->first()->status);
    }

    public function test_saving_with_publish_while_review_is_pending_keeps_the_edit_and_the_publish_request(): void
    {
        $admin = $this->admin();
        $article = $this->article([], ['need_review' => 1]);
        $this->check($article, ['decision' => 'passed', 'score' => 96]);

        $this->save($admin, $article, ['content' => '人工重写后的正文内容。', 'status' => 'published'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('message', __('article_quality_flow.saved.waiting_review'));

        $article->refresh();
        $this->assertSame('人工重写后的正文内容。', $article->content);
        $this->assertSame('immediate', $article->publication_intent);
        $this->assertSame('draft', $article->status);

        $recheck = $this->check($article, ['decision' => 'passed', 'score' => 96]);
        $this->assertNotNull($recheck);
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'approve', $admin->id);
        $this->assertSame('published', $article->fresh()->status);
    }

    public function test_saving_with_publish_on_a_rejected_article_keeps_the_edit_and_explains_why(): void
    {
        $admin = $this->admin();
        $article = $this->article(['review_status' => 'rejected'], ['need_review' => 1]);

        $this->save($admin, $article, ['content' => '修改后的正文内容。', 'status' => 'published'])
            ->assertSessionHasErrors();
        $this->assertSame(__('article_quality_flow.saved.review_rejected'), session('errors')->first());

        $this->assertSame('修改后的正文内容。', $article->fresh()->content);
        $this->assertSame('draft', $article->fresh()->status);
        $this->assertNotSame('immediate', $article->fresh()->publication_intent);
    }

    public function test_saving_with_publish_tells_the_editor_that_the_article_is_waiting_for_inspection(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 40]);

        $this->save($admin, $article, ['content' => '人工改正后的正文内容。', 'status' => 'published'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('message', __('article_quality_flow.saved.waiting_quality'));

        $this->assertSame('immediate', $article->fresh()->publication_intent);
        $this->assertSame('queued', $article->latestAiQualityCheck()->first()->status);
    }

    /** @return array<string, array{array<string, mixed>, string, bool}> 最后一项表示仅超级管理员可以放行 */
    public static function elevatedBlockers(): array
    {
        return [
            'blocked by the model' => [['decision' => 'blocked', 'score' => 92, 'gate_reasons' => ['confirmed_hard_blocker']], 'ai_quality_blocked', true],
            'score below the reviewer floor' => [['decision' => 'needs_review', 'score' => 40], 'ai_quality_low_score', true],
            'technical failure' => [['status' => 'failed', 'decision' => 'error', 'score' => null, 'error_code' => 'provider_gateway_error'], 'ai_quality_failed', false],
            'stalled worker' => [['status' => 'running', 'decision' => null, 'score' => null, 'deadline_at' => '2020-01-01 00:00:00'], 'ai_quality_stalled', false],
        ];
    }

    /** @param array<string, mixed> $state */
    #[DataProvider('elevatedBlockers')]
    public function test_an_administrator_can_release_and_publish_with_reason_and_audit(array $state, string $blocker, bool $superAdminOnly): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $check = $this->check($article, $state);
        if ($superAdminOnly) {
            $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1])->assertSessionHasErrors();
            $this->assertSame(__('article_quality_flow.errors.refused_forbidden'), session('errors')->first());
            $this->assertSame([0, 'draft'], [ArticleAiQualityRelease::query()->count(), $article->fresh()->status]);
            $admin = $this->admin('super_admin');
        }

        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('message', __('article_quality_flow.release.published'));

        $this->assertSame('published', $article->fresh()->status);
        $release = ArticleAiQualityRelease::query()->sole();
        $this->assertSame($blocker, $release->blocker_code);
        $this->assertSame(ArticleAiQualityRelease::LEVEL_ELEVATED, $release->level);
        $this->assertSame($admin->id, $release->admin_id);
        $this->assertNotNull($release->used_at);
        $this->assertFalse((bool) $check->fresh()->is_overridden, '质检结论本身不能被改写');
        $event = AiQualityAuditEvent::query()->where('event_type', 'article_quality_release_granted')->sole();
        $this->assertSame([$article->id, $admin->id, $blocker], [(int) $event->article_id, (int) $event->admin_id, $event->reason_code]);
        $this->assertNotNull($event->occurred_at);
        $this->assertSame($check->id, (int) $event->article_ai_quality_check_id);
        $this->assertSame($state['decision'], $event->metadata['overridden_decision']);
        $this->assertSame($state['score'], $event->metadata['overridden_score']);
        $this->assertSame('已逐条核对客户提供的盖章材料', $event->metadata['reason']);
        $this->assertSame([$state['decision'], $state['score'], '已逐条核对客户提供的盖章材料'], [$release->decision, $release->score, $release->reason]);
        foreach (['distribution_enqueue', 'distribution_send', 'distribution_send_fenced', 'browser_publication_claim'] as $trigger) {
            $this->assertSame($check->id, app(ArticleAiQualityGate::class)->check($article->fresh(), $trigger)?->id, $trigger);
        }
    }

    /** @return array<string, array{array<string, mixed>|null, string}> */
    public static function unresolvedRechecks(): array
    {
        return [
            'recheck failed' => [['status' => 'failed', 'decision' => 'error', 'score' => null], 'ai_quality_failed'],
            'recheck stalled' => [['status' => 'running', 'decision' => null, 'score' => null, 'deadline_at' => '2020-01-01 00:00:00'], 'ai_quality_stalled'],
            'only a sample was rechecked' => [['decision' => 'needs_review', 'score' => 80, 'inspection_scope' => 'fallback_sampled'], 'ai_quality_low_score'],
            'model switched off' => [null, 'ai_quality_config_unavailable'],
        ];
    }

    /** @param array<string, mixed>|null $recheck */
    #[DataProvider('unresolvedRechecks')]
    public function test_a_refused_text_stays_with_the_super_administrator_until_a_full_recheck_concludes(?array $recheck, string $blocker): void
    {
        $admin = $this->admin();
        $article = $this->article([], ['ai_quality_timeout_sampling_enabled' => true]);
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $recheck === null ? AiModel::query()->update(['status' => 'inactive']) : $this->check($article, $recheck, true);
        $payload = ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1];
        $assessment = app(ArticleAiQualityReleaseService::class)->assess($article->fresh());
        $this->assertContains($assessment['code'], [$blocker, 'ai_quality_sampled_stale']);

        $this->release($admin, $article, $payload)->assertSessionHasErrors();
        $this->assertSame([0, 'draft'], [ArticleAiQualityRelease::query()->count(), $article->fresh()->status]);
        if ($assessment['level'] === null) {
            return;
        }
        $this->assertSame(__('article_quality_flow.errors.refused_forbidden'), session('errors')->first());
        $this->actingAs($admin, 'admin')->get(route('admin.articles.edit', ['articleId' => $article->id]))
            ->assertOk()->assertSee(__('article_quality_flow.release.refused_no_permission'));

        $this->release($this->admin('super_admin'), $article, $payload)->assertSessionHasNoErrors();
        $this->assertSame('published', $article->fresh()->status);
    }

    /** 每条都是普通账号能自行完成的操作，做完后被禁止的正文仍然不能发布。 */
    public static function refusalBypasses(): array
    {
        return array_map(static fn (string $case): array => [$case], array_combine($cases = [
            'staff turns inspection off', 'article moves to a task without inspection', 'staff lowers the thresholds',
            'recheck under lowered thresholds', 'recalculated result from before the upgrade', 'sampled recheck passes',
            'reviewer confirms a recalculated result',
        ], $cases));
    }

    #[DataProvider('refusalBypasses')]
    public function test_a_refused_text_cannot_be_published_by_changing_its_surroundings(string $case): void
    {
        $article = $this->article(['publication_intent' => 'scheduled'], ['status' => 'paused', 'ai_quality_timeout_sampling_enabled' => true, 'ai_quality_manual_override_min_score' => 75]);
        $staff = $this->member($article, 'staff');
        $refused = $this->check($article, $this->scored(85, 75));
        $this->assertSame(['blocked', 70], [$refused->decision, (int) $refused->score]);
        $task = $article->task;
        $lower = ['ai_quality_pass_score' => 65, 'ai_quality_manual_override_min_score' => 50];
        match ($case) {
            'staff turns inspection off' => app(TaskLifecycleService::class)->updateTask($task->id, ['ai_quality_enabled' => 0], false, $staff->id),
            'article moves to a task without inspection' => $this->moveToTaskWithoutInspection($article),
            'staff lowers the thresholds' => app(TaskLifecycleService::class)->updateTask($task->id, $lower, false, $staff->id),
            'recheck under lowered thresholds' => $task->update($lower) && $this->check($article, $this->scored(65, 50), true),
            'recalculated result from before the upgrade' => $task->update($lower) && $this->recalculated($article, $refused, $this->scored(65, 50)),
            'sampled recheck passes' => $this->check($article, $this->sampledPass(), true),
            'reviewer confirms a recalculated result' => $task->update(['ai_quality_manual_override_min_score' => 60])
                && $this->recalculated($article, $refused, $this->scored(85, 60))->update(['is_overridden' => true]),
        };

        foreach (['worker_publish', 'ai_quality_passed', 'distribution_enqueue', 'manual_publish'] as $trigger) {
            try {
                app(ArticleAiQualityGate::class)->check($article->fresh(), $trigger, $staff->id);
                $this->fail($trigger.' must not publish a refused text');
            } catch (ArticleAiQualityGateException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
        $workflow = app(ArticlePublicationEligibilityService::class)->evaluate($article->fresh());
        $this->assertTrue($workflow['quality_refused']);
        $this->assertFalse($workflow['can_publish']);
        $payload = ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1];
        foreach ([$staff, $this->admin()] as $account) {
            $this->release($account, $article, $payload)->assertSessionHasErrors();
            session()->flush();
        }
        $this->assertSame([0, 'draft'], [ArticleAiQualityRelease::query()->count(), $article->fresh()->status]);
        if ($case === 'staff lowers the thresholds') {
            $this->check($article, ['decision' => 'passed', 'score' => 90], true);
            app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $staff->id);
            $this->assertSame('published', $article->fresh()->status, '达到原放行线的完整重检可以解除禁止');

            return;
        }

        if (in_array($case, ['staff turns inspection off', 'recalculated result from before the upgrade'], true)) {
            $this->actingAs($staff, 'admin')->get(route('admin.articles.edit', ['articleId' => $article->id]))->assertOk()
                ->assertSee('data-blocking-reason="ai_quality_blocked"', false)->assertSee(__('article_quality_flow.release.refused_no_permission'))
                ->assertSee('data-refusal-stands', false);
        }
        $this->release($this->admin('super_admin'), $article, $payload)->assertSessionHasNoErrors();
        $this->assertSame('published', $article->fresh()->status);
        $this->assertTrue(ArticleAiQualityRelease::query()->sole()->acknowledged['refused']);
        app(ArticleAiQualityGate::class)->check($article->fresh(), 'distribution_enqueue');
    }

    public function test_staff_cannot_publish_a_refused_text_after_switching_inspection_off_through_the_page_and_the_api(): void
    {
        $article = $this->article([], ['status' => 'paused']);
        $staff = $this->member($article, 'staff');
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $article->task->update(['ai_quality_enabled' => false]);

        $this->actingAs($staff, 'admin')->postJson(route('admin.articles.batch.update-status'), ['article_ids' => [$article->id], 'new_status' => 'published']);
        $this->assertSame('draft', $article->fresh()->status);
        $this->withToken($this->admin()->createToken('publish', ['articles:publish'])->plainTextToken)
            ->postJson("/api/v1/articles/{$article->id}/publish", [], ['X-Idempotency-Key' => 'inspection-off'])->assertStatus(409);
        $this->assertSame('draft', $article->fresh()->status);

        $this->save($staff, $article, ['content' => '已删除问题表述并重写的正文。'])->assertSessionHasNoErrors();
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $staff->id);
        $this->assertSame('published', $article->fresh()->status);
    }

    public function test_an_article_published_before_the_upgrade_keeps_its_deliveries_when_inspection_is_off(): void
    {
        $article = $this->article(['status' => 'published', 'published_at' => now(), 'publication_intent' => 'none']);
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $article->task->update(['ai_quality_enabled' => false]);

        foreach (['distribution_enqueue', 'distribution_send', 'published_content_update'] as $trigger) {
            $this->assertNull(app(ArticleAiQualityGate::class)->check($article->fresh(), $trigger));
        }
        $this->assertFalse(app(ArticlePublicationEligibilityService::class)->evaluate($article->fresh())['quality_refused']);
    }

    public function test_a_super_administrator_can_lift_score_refusals_by_lowering_the_threshold(): void
    {
        $article = $this->article([], ['status' => 'paused', 'ai_quality_manual_override_min_score' => 75]);
        $this->check($article, $this->scored(85, 75));

        app(TaskLifecycleService::class)->updateTask($article->task_id, ['ai_quality_manual_override_min_score' => 60], true, $this->admin('super_admin')->id);

        $latest = $article->fresh()->latestAiQualityCheck;
        $this->assertSame(['completed', 'needs_review', true], [$latest->status, $latest->decision, $latest->execution_meta['threshold_recalculation']['authorized']]);
        $this->assertNull(app(ArticleAiQualityReleaseLedger::class)->standingRefusal($article->fresh()));
        $this->release($this->member($article, 'staff'), $article, ['publish_after_release' => 1])->assertSessionHasNoErrors();
        $this->assertSame('published', $article->fresh()->status);
    }

    public function test_a_temporary_threshold_increase_does_not_leave_a_reviewable_text_refused(): void
    {
        $article = $this->article([], ['status' => 'paused']);
        $staff = $this->member($article, 'staff');
        $this->assertSame('needs_review', $this->check($article, $this->scored(85, 70))->decision);

        $this->setReleaseLine($article, 75, $staff);
        $this->assertSame('blocked', $article->fresh()->latestAiQualityCheck->decision);
        $this->assertNotNull($this->refusal($article));
        $this->setReleaseLine($article, 70, $staff);
        $this->assertNull($this->refusal($article));

        // 之后重检失败，仍是技术问题，由普通管理员处理。
        $this->check($article, ['status' => 'failed', 'decision' => 'error', 'score' => null], true);
        $this->release($this->admin(), $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1])->assertSessionHasNoErrors();
        $this->assertSame('published', $article->fresh()->status);
    }

    public function test_a_line_raised_by_a_super_administrator_is_not_undone_by_other_accounts(): void
    {
        $article = $this->article([], ['status' => 'paused', 'ai_quality_timeout_sampling_enabled' => true]);
        $staff = $this->member($article, 'staff');
        $this->check($article, $this->scored(85, 70));
        $this->setReleaseLine($article, 75, $this->admin('super_admin'));

        $this->check($article, $this->sampledPass(), true);
        $this->assertNotNull($this->refusal($article));

        $this->setReleaseLine($article, 70, $staff);
        $this->assertSame('needs_review', $this->check($article, $this->scored(85, 70), true)->decision);
        $this->release($staff, $article, ['publish_after_release' => 1])->assertSessionHasErrors();
        $this->assertSame('draft', $article->fresh()->status);
    }

    public function test_a_line_lowered_by_a_super_administrator_applies_to_the_next_inspection(): void
    {
        $article = $this->article([], ['status' => 'paused', 'ai_quality_manual_override_min_score' => 75]);
        $staff = $this->member($article, 'staff');
        $this->check($article, $this->scored(85, 75));
        $this->check($article, ['status' => 'failed', 'decision' => 'error', 'score' => null], true);

        $this->setReleaseLine($article, 60, $this->admin('super_admin'));
        $this->assertNotNull($this->refusal($article));
        $this->check($article, $this->scored(85, 60), true);

        $this->assertNull($this->refusal($article));
        $this->release($staff, $article, ['publish_after_release' => 1])->assertSessionHasNoErrors();
        $this->assertSame('published', $article->fresh()->status);
    }

    public function test_an_unrelated_change_by_a_super_administrator_does_not_lift_a_refusal(): void
    {
        $article = $this->article([], ['status' => 'paused', 'ai_quality_manual_override_min_score' => 75]);
        $staff = $this->member($article, 'staff');
        $this->check($article, $this->scored(85, 75));
        $this->setReleaseLine($article, 60, $staff);
        $this->check($article, $this->scored(85, 60), true);

        app(TaskLifecycleService::class)->updateTask($article->task_id, ['ai_quality_pass_score' => 90], true, $this->admin('super_admin')->id);

        $this->assertNotNull($this->refusal($article));
        $this->release($staff, $article, ['publish_after_release' => 1])->assertSessionHasErrors();
    }

    public function test_changing_only_keywords_does_not_lift_a_refusal(): void
    {
        $article = $this->article([], ['status' => 'paused', 'ai_quality_manual_override_min_score' => 75]);
        $staff = $this->member($article, 'staff');
        $this->check($article, $this->scored(85, 75));

        $this->setReleaseLine($article, 50, $staff);
        $this->save($staff, $article, ['keywords' => '新关键词'])->assertSessionHasNoErrors();
        $this->check($article, $this->scored(85, 50), true);
        $this->release($staff, $article, ['publish_after_release' => 1])->assertSessionHasErrors();

        $article->task->update(['ai_quality_enabled' => false]);
        $this->assertPublishRefused($article, $staff);

        // 摘要、关键词等问题改好后，重新质检通过即可解除。
        $article->task->update(['ai_quality_enabled' => true]);
        $this->check($article, ['decision' => 'passed', 'score' => 96], true);
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $staff->id);
        $this->assertSame('published', $article->fresh()->status);
    }

    #[DataProvider('visibleArticleEdits')]
    public function test_a_refused_text_cannot_return_to_a_visible_article(string $scope, string $via): void
    {
        $article = $this->article([], ['publish_scope' => $scope]);
        $staff = $this->member($article, 'staff');
        $refused = $article->content;
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $article->task->update(['ai_quality_enabled' => false]);
        $this->save($staff, $article, ['content' => '无害的占位正文。'])->assertSessionHasNoErrors();
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $staff->id);
        $this->assertSame($scope === 'distribution_only' ? 'private' : 'published', $article->fresh()->status);

        if ($via === 'page') {
            $this->save($staff, $article, ['content' => $refused])->assertSessionHasErrors();
        } else {
            $this->withToken($this->admin()->createToken('edit', ['articles:write', 'articles:publish'])->plainTextToken)
                ->patchJson("/api/v1/articles/{$article->id}", ['content' => $refused, 'config_version' => max(1, (int) $article->fresh()->ai_quality_policy_version)], ['X-Idempotency-Key' => 'restore'])
                ->assertStatus(409);
        }

        $this->assertSame('无害的占位正文。', $article->fresh()->content);
        $this->save($staff, $article, ['content' => '再次改写的正文。'])->assertSessionHasNoErrors();
        $this->assertSame('再次改写的正文。', $article->fresh()->content);
    }

    /** @return array<string, array{string, string}> */
    public static function visibleArticleEdits(): array
    {
        return [
            '主站文章，后台编辑' => ['local_and_distribution', 'page'],
            '主站文章，API 编辑' => ['local_and_distribution', 'api'],
            '仅分发文章，后台编辑' => ['distribution_only', 'page'],
            '仅分发文章，API 编辑' => ['distribution_only', 'api'],
        ];
    }

    public function test_keywords_stay_editable_after_a_super_administrator_released_the_text(): void
    {
        $article = $this->article();
        $staff = $this->member($article, 'staff');
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $article->task->update(['ai_quality_enabled' => false]);
        $this->release($this->admin('super_admin'), $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1])->assertSessionHasNoErrors();
        $this->assertSame('published', $article->fresh()->status);

        $this->save($staff, $article, ['keywords' => '新关键词'])->assertSessionHasNoErrors();
        $this->assertSame('新关键词', $article->fresh()->keywords);
    }

    #[DataProvider('articlesPublishedBeforeTheUpgrade')]
    public function test_published_articles_keep_their_deliveries_after_the_upgrade(string $case): void
    {
        $article = $this->article([], [
            'ai_quality_timeout_sampling_enabled' => true, 'ai_quality_manual_override_min_score' => 75,
            'publish_scope' => $case === 'distribution_only' ? 'distribution_only' : 'local_and_distribution',
        ]);
        $refused = $this->check($article, $this->scored(85, 75));
        if ($case === 'recalculated') {
            $article->task->update(['ai_quality_pass_score' => 65, 'ai_quality_manual_override_min_score' => 60]);
            $this->recalculated($article, $refused, $this->scored(65, 60));
        } elseif ($case === 'sampled') {
            $this->check($article, $this->sampledPass(), true);
        } else {
            $article->task->update(['ai_quality_enabled' => false]);
        }
        $article->update(['status' => $case === 'distribution_only' ? 'private' : 'published', 'publication_intent' => 'none', 'review_status' => 'auto_approved']);

        foreach (['distribution_enqueue', 'distribution_send'] as $trigger) {
            app(ArticleAiQualityGate::class)->check($article->fresh(), $trigger);
        }
        $workflow = app(ArticlePublicationEligibilityService::class)->evaluate($article->fresh());
        $this->assertFalse($workflow['quality_refused']);
        $this->assertNotContains('ai_quality_blocked', $workflow['blocking_reasons']);
    }

    /** @return array<string, array{string}> */
    public static function articlesPublishedBeforeTheUpgrade(): array
    {
        return ['旧版按新分数线重算后发布' => ['recalculated'], '抽样通过后发布' => ['sampled'], '仅分发，之后关闭质检' => ['distribution_only']];
    }

    public function test_an_article_published_before_the_upgrade_stays_editable_without_touching_its_text(): void
    {
        $city = $this->citySubsite();
        $article = $this->article([], ['publish_scope' => 'local_and_distribution']);
        $staff = $this->member($article, 'staff');
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $article->task->update(['ai_quality_enabled' => false]);
        $article->update(['status' => 'published', 'published_at' => now(), 'publication_intent' => 'none', 'review_status' => 'auto_approved']);
        CitySubsiteArticle::query()->create(['city_subsite_id' => $city->id, 'article_id' => $article->id, 'source_type' => 'manual', 'status' => 'published']);

        $this->save($staff, $article, ['keywords' => '后台关键词'])->assertSessionHasNoErrors();
        $this->assertSame(['published', '后台关键词'], [$article->fresh()->status, $article->fresh()->keywords]);
        $this->withToken($this->admin()->createToken('edit', ['articles:write', 'articles:publish'])->plainTextToken)
            ->patchJson("/api/v1/articles/{$article->id}", ['keywords' => '接口关键词', 'config_version' => max(1, (int) $article->fresh()->ai_quality_policy_version)], ['X-Idempotency-Key' => 'keywords'])
            ->assertOk();
        $this->assertSame('接口关键词', $article->fresh()->keywords);

        // 从主站撤下只会减少展示，不受旧结论限制。
        $this->save($staff, $article, ['status' => 'private'])->assertSessionHasNoErrors();
        $this->assertSame('private', $article->fresh()->status);
    }

    public function test_a_published_article_is_still_held_when_its_latest_inspection_refuses_it(): void
    {
        $article = $this->article(['status' => 'published', 'published_at' => now(), 'publication_intent' => 'none', 'review_status' => 'auto_approved']);
        $this->check($article, ['decision' => 'blocked', 'score' => 30, 'gate_reasons' => ['confirmed_hard_blocker']]);

        $this->assertTrue(app(ArticlePublicationEligibilityService::class)->evaluate($article->fresh())['quality_refused']);
        $this->expectException(ArticleAiQualityGateException::class);
        app(ArticleAiQualityGate::class)->check($article->fresh(), 'distribution_send');
    }

    public function test_a_refused_text_cannot_be_shown_through_a_city_site(): void
    {
        $city = $this->citySubsite();
        $root = $this->admin('super_admin');
        $article = $this->article(['status' => 'private', 'review_status' => 'auto_approved']);
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $assign = fn (Admin $admin): TestResponse => $this->actingAs($admin, 'admin')
            ->post(route('admin.subsite-contents.articles.manual-assign'), ['article_id' => $article->id, 'adcodes' => [$city->region_adcode]]);

        $assign($root)->assertSessionHasErrors();
        $this->assertSame(0, CitySubsiteArticle::query()->count());

        // 已有的隐藏记录不能借批量发布、编辑或 AI 管家显示出来。
        $item = CitySubsiteArticle::query()->create(['city_subsite_id' => $city->id, 'article_id' => $article->id, 'source_type' => 'manual', 'status' => 'hidden']);
        $this->actingAs($root, 'admin')->post(route('admin.subsite-contents.articles.batch'), ['action' => 'publish', 'item_ids' => [$item->id]])->assertSessionHasErrors();
        $this->actingAs($root, 'admin')->put(route('admin.subsite-contents.articles.update', $item), ['status' => 'published'])->assertSessionHasErrors();
        try {
            app(Phase3DistributionSiteCapabilities::class)->invoke($root, app(ProjectContextResolver::class)->fullAuthorizedScope($root), 'geoflow_subsite_contents', 'update_article_override', ['subsite_article_id' => $item->id, 'status' => 'published']);
            $this->fail('AI 管家不应能显示被禁止的正文');
        } catch (AuthorizationException) {
            $this->assertSame('hidden', $item->fresh()->status);
        }

        $this->release($root, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1])->assertSessionHasNoErrors();
        $assign($root)->assertSessionHasNoErrors();
        $this->assertSame('published', $item->fresh()->status);
    }

    public function test_an_article_shown_on_a_city_site_cannot_switch_to_a_refused_text(): void
    {
        $city = $this->citySubsite();
        $admin = $this->admin();
        $article = $this->article(['status' => 'private', 'review_status' => 'auto_approved']);
        $refused = $article->content;
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $article->update(['content' => '无害的占位正文。']);
        CitySubsiteArticle::query()->create(['city_subsite_id' => $city->id, 'article_id' => $article->id, 'source_type' => 'manual', 'status' => 'published']);

        $this->save($admin, $article, ['content' => $refused])->assertSessionHasErrors();
        $this->assertSame('无害的占位正文。', $article->fresh()->content);

        $article->update(['status' => 'draft', 'content' => $refused]);
        $this->save($admin, $article, ['status' => 'private'])->assertSessionHasErrors();
        $this->assertSame('draft', $article->fresh()->status);
    }

    #[DataProvider('ordinaryReleasesOfPublishedArticles')]
    public function test_an_ordinary_release_of_a_published_article_does_not_settle_its_refusal(string $case): void
    {
        $article = $this->article(['review_status' => 'auto_approved'], ['status' => 'paused', 'ai_quality_manual_override_min_score' => 75]);
        $staff = $this->member($article, 'staff');
        $this->check($article, ['decision' => 'passed', 'score' => 95]);
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $staff->id);
        $this->check($article, $this->scored(85, 75), true);

        if ($case === 'failed recheck') {
            $this->check($article, ['status' => 'failed', 'decision' => 'error', 'score' => null], true);
            $this->release($this->admin(), $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1])->assertSessionHasErrors();
        } else {
            $this->setReleaseLine($article, 60, $staff);
            $this->check($article, $this->scored(85, 60), true);
            $this->release($staff, $article)->assertSessionHasNoErrors();
        }

        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'hold', $staff->id);
        $this->assertPublishRefused($article, $staff, $case === 'failed recheck' ? 'article_ai_quality_failed' : 'article_ai_quality_blocked');
    }

    /** @return array<string, array{string}> */
    public static function ordinaryReleasesOfPublishedArticles(): array
    {
        return ['重检失败后由管理员放行' => ['failed recheck'], '调低分数线后由审核人确认' => ['lowered line']];
    }

    public function test_a_super_administrator_release_restores_the_deliveries_of_a_published_article(): void
    {
        $article = $this->article(['review_status' => 'auto_approved']);
        $root = $this->admin('super_admin');
        $this->check($article, ['decision' => 'passed', 'score' => 95]);
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $root->id);
        $refused = $this->check($article, ['decision' => 'blocked', 'score' => 30], true);
        $this->assertDeliveryRefused($article);

        $this->release($root, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1])->assertSessionHasNoErrors();

        foreach (['distribution_enqueue', 'distribution_send'] as $trigger) {
            $this->assertSame($refused->id, app(ArticleAiQualityGate::class)->check($article->fresh(), $trigger)?->id);
        }
    }

    public function test_an_article_first_inspected_under_a_temporarily_raised_line_can_be_reinspected(): void
    {
        $article = $this->article([], ['status' => 'paused']);
        $staff = $this->member($article, 'staff');
        $this->setReleaseLine($article, 75, $staff);
        $this->assertSame('blocked', $this->check($article, $this->scored(85, 75))->decision);
        $this->setReleaseLine($article, 70, $staff);
        $this->assertNotNull($this->refusal($article));

        $this->check($article, $this->scored(85, 70), true);

        $this->assertNull($this->refusal($article));
        $this->release($staff, $article, ['publish_after_release' => 1])->assertSessionHasNoErrors();
        $this->assertSame('published', $article->fresh()->status);

        // 再调低到原来的放行线以下，仍不能解除禁止结论。
        $low = $this->article(['content' => '另一篇待检查正文。'], ['status' => 'paused', 'ai_quality_manual_override_min_score' => 75]);
        $lowStaff = $this->member($low, 'staff');
        $this->setReleaseLine($low, 80, $lowStaff);
        $this->check($low, $this->scored(85, 80));
        $this->setReleaseLine($low, 60, $lowStaff);
        $this->check($low, $this->scored(85, 60), true);
        $this->assertNotNull($this->refusal($low));
    }

    public function test_a_published_article_can_be_taken_down_and_changed_in_one_save(): void
    {
        foreach (['draft', 'private'] as $status) {
            $article = $this->article(['review_status' => 'auto_approved']);
            $staff = $this->member($article, 'staff');
            $refused = $article->content;
            $this->check($article, ['decision' => 'blocked', 'score' => 30]);
            $article->task->update(['ai_quality_enabled' => false]);
            $this->save($staff, $article, ['content' => '无害的占位正文。', 'status' => 'published'])->assertSessionHasNoErrors();
            $this->assertSame('published', $article->fresh()->status);

            $this->save($staff, $article, ['content' => $refused, 'status' => $status])->assertSessionHasNoErrors();
            $this->assertSame([$status, $refused], [$article->fresh()->status, $article->fresh()->content]);
        }
    }

    public function test_a_refused_publish_request_does_not_leave_the_text_on_a_city_site(): void
    {
        $city = $this->citySubsite();
        $article = $this->article(['status' => 'private', 'review_status' => 'auto_approved']);
        $refused = $article->content;
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $article->task->update(['ai_quality_enabled' => false]);
        $article->update(['content' => '无害的占位正文。']);
        CitySubsiteArticle::query()->create(['city_subsite_id' => $city->id, 'article_id' => $article->id, 'source_type' => 'manual', 'status' => 'published']);

        foreach (['published', 'private'] as $status) {
            $this->save($this->admin(), $article, ['content' => $refused, 'status' => $status])->assertSessionHasErrors();
            $this->assertSame(['private', '无害的占位正文。'], [$article->fresh()->status, $article->fresh()->content]);
        }
    }

    public function test_publishing_a_delivered_article_again_does_not_interrupt_its_deliveries(): void
    {
        $article = $this->article(['status' => 'private', 'publication_intent' => 'none', 'review_status' => 'auto_approved'], ['publish_scope' => 'distribution_only']);
        $staff = $this->member($article, 'staff');
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $article->task->update(['ai_quality_enabled' => false]);

        $this->assertPublishRefused($article, $staff);

        $this->assertSame(['private', 'none'], [$article->fresh()->status, $article->fresh()->publication_intent]);
        $this->assertNull(app(ArticleAiQualityGate::class)->check($article->fresh(), 'distribution_enqueue'));
    }

    public function test_a_delivered_article_refused_later_cannot_be_added_to_a_city_site(): void
    {
        $city = $this->citySubsite();
        $root = $this->admin('super_admin');
        $article = $this->article(['review_status' => 'auto_approved'], ['publish_scope' => 'distribution_only']);
        $this->check($article, ['decision' => 'passed', 'score' => 95]);
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $root->id);
        $this->check($article, ['decision' => 'blocked', 'score' => 30], true);

        foreach ([true, false] as $inspection) {
            $article->task->update(['ai_quality_enabled' => $inspection]);
            $this->actingAs($root, 'admin')->post(route('admin.subsite-contents.articles.manual-assign'), ['article_id' => $article->id, 'adcodes' => [$city->region_adcode]])
                ->assertSessionHasErrors();
        }
        $this->assertSame(0, CitySubsiteArticle::query()->count());
    }

    public function test_a_trashed_article_cannot_be_shown_on_a_city_site_before_it_is_restored(): void
    {
        $city = $this->citySubsite();
        $root = $this->admin('super_admin');
        $article = $this->article(['status' => 'private', 'review_status' => 'auto_approved']);
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $item = CitySubsiteArticle::query()->create(['city_subsite_id' => $city->id, 'article_id' => $article->id, 'source_type' => 'manual', 'status' => 'hidden']);
        $article->delete();

        $this->actingAs($root, 'admin')->post(route('admin.subsite-contents.articles.batch'), ['action' => 'publish', 'item_ids' => [$item->id]])->assertSessionHasErrors();
        $this->actingAs($root, 'admin')->put(route('admin.subsite-contents.articles.update', $item), ['status' => 'published'])->assertSessionHasErrors();
        try {
            app(Phase3DistributionSiteCapabilities::class)->invoke($root, app(ProjectContextResolver::class)->fullAuthorizedScope($root), 'geoflow_subsite_contents', 'update_article_override', ['subsite_article_id' => $item->id, 'status' => 'published']);
            $this->fail('AI 管家不应能显示回收站中被禁止的正文');
        } catch (AuthorizationException) {
            $this->assertSame('hidden', $item->fresh()->status);
        }
    }

    public function test_the_release_form_says_when_a_confirmation_lets_the_schedule_publish(): void
    {
        $article = $this->article(['publication_intent' => 'scheduled']);
        $this->check($article, ['decision' => 'needs_review', 'score' => 78]);
        $page = fn (): TestResponse => $this->actingAs($this->admin(), 'admin')->get(route('admin.articles.edit', ['articleId' => $article->id]))->assertOk();

        $page()->assertSee(__('article_quality_flow.release.scheduled_note'));
        $article->update(['publication_intent' => 'hold']);
        $page()->assertDontSee('data-release-schedule-note', false);
    }

    public function test_a_publish_attempt_does_not_erase_a_sampled_refusal(): void
    {
        $admin = $this->admin();
        $article = $this->article([], ['ai_quality_timeout_sampling_enabled' => true]);
        $refused = $this->check($article, ['decision' => 'blocked', 'score' => 30, 'inspection_scope' => 'fallback_sampled', 'gate_reasons' => ['confirmed_hard_blocker']]);
        try {
            app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);
        } catch (ArticleAiQualityGateException) {
            // 触发一次全文重检即可，具体提示不在本用例范围内。
        }
        $this->assertSame(['stale', 'blocked'], [$refused->fresh()->status, $refused->fresh()->decision]);
        $article->fresh()->latestAiQualityCheck->forceFill(['status' => 'failed', 'decision' => 'error', 'active_dedupe_key' => null, 'finished_at' => now()])->save();

        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1])->assertSessionHasErrors();

        $this->assertSame([0, 'draft'], [ArticleAiQualityRelease::query()->count(), $article->fresh()->status]);
    }

    public function test_a_refusal_is_remembered_no_matter_how_many_other_versions_were_inspected(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $original = $article->content;
        $refused = $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $article->update(['content' => '另一份正文。']);
        foreach (range(1, 21) as $ignored) {
            $this->check($article, ['decision' => 'needs_review', 'score' => 78], true);
        }
        $article->update(['content' => $original]);
        $this->check($article, ['status' => 'failed', 'decision' => 'error', 'score' => null], true);

        $this->assertSame($refused->id, app(ArticleAiQualityReleaseLedger::class)->standingRefusal($article->fresh())?->id);
        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1])->assertSessionHasErrors();
    }

    public function test_a_reviewer_confirmation_lets_the_schedule_continue_but_never_for_a_refused_text(): void
    {
        $article = $this->article(['publication_intent' => 'scheduled']);
        $staff = $this->member($article, 'staff');
        $check = $this->check($article, ['decision' => 'needs_review', 'score' => 78]);
        $this->release($staff, $article)->assertSessionHasNoErrors();
        $this->assertSame($check->id, app(ArticleAiQualityGate::class)->check($article->fresh(), 'worker_publish')?->id);

        $this->check($article, ['decision' => 'blocked', 'score' => 30, 'gate_reasons' => ['confirmed_hard_blocker']], true);
        $this->expectException(ArticleAiQualityGateException::class);
        app(ArticleAiQualityGate::class)->check($article->fresh(), 'worker_publish');
    }

    public function test_an_earlier_reviewer_release_is_not_reused_on_an_outdated_result(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $this->check($article, ['decision' => 'needs_review', 'score' => 78]);
        $this->release($admin, $article)->assertSessionHasNoErrors();
        $this->save($admin, $article, ['content' => '改写后的待检查正文。'])->assertSessionHasNoErrors();
        $this->check($article, ['decision' => 'needs_review', 'score' => 78]);
        KnowledgeBase::query()->firstOrFail()->update(['content' => '更新后的核验依据。']);
        $article->task->update(['ai_quality_pass_score' => 90]);

        try {
            app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);
        } catch (ArticleAiQualityGateException) {
            // 依据变化后应重新质检，具体提示不在本用例范围内。
        }

        $this->assertSame([1, 'draft'], [ArticleAiQualityRelease::query()->count(), $article->fresh()->status]);
    }

    public function test_an_article_assigned_to_a_hosted_site_is_released_only_by_a_super_administrator(): void
    {
        $article = $this->article();
        $channel = DistributionChannel::query()->create([
            'name' => '托管站', 'domain' => 'https://assigned.example.test', 'endpoint_url' => 'https://assigned.example.test',
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE, 'status' => 'active',
        ]);
        $profile = HostedSiteProfile::query()->create(['distribution_channel_id' => $channel->id, 'hostname' => 'assigned.example.test', 'root_domain' => 'example.test', 'site_name' => '托管站']);
        HostedSiteArticleAssignment::query()->create([
            'article_id' => $article->id, 'hosted_site_profile_id' => $profile->id, 'content_fingerprint' => hash('sha256', 'x'),
            'capacity_date' => now()->toDateString(), 'assigned_at' => now(),
        ]);
        $this->check($article, ['decision' => 'needs_review', 'score' => 78]);
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')->get(route('admin.articles.edit', ['articleId' => $article->id]))
            ->assertOk()->assertSee(__('article_quality_flow.release.hosted_no_permission'));
        $this->release($admin, $article)->assertSessionHasErrors();
        $this->assertFalse((bool) $article->fresh()->latestAiQualityCheck->is_overridden);

        $this->release($this->admin('super_admin'), $article)->assertSessionHasNoErrors();
        $this->assertTrue((bool) $article->fresh()->latestAiQualityCheck->is_overridden);
    }

    public function test_an_administrator_can_release_an_edited_text_whose_inspection_failed(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $this->save($admin, $article, ['content' => '已删除问题表述并重写的正文。'])->assertSessionHasNoErrors();
        $this->check($article, ['status' => 'failed', 'decision' => 'error', 'score' => null]);

        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1])->assertSessionHasNoErrors();

        $this->assertSame('published', $article->fresh()->status);
    }

    public function test_an_earlier_release_is_not_revived_by_queueing_another_recheck_after_a_refusal(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $this->check($article, ['status' => 'failed', 'decision' => 'error', 'score' => null]);
        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, ArticleAiQualityRelease::query()->count());
        $this->check($article, ['decision' => 'blocked', 'score' => 30], true);
        $this->check($article, ['status' => 'queued', 'decision' => null, 'score' => null, 'finished_at' => null], true);

        try {
            app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);
        } catch (ArticleAiQualityGateException) {
            // 具体原因由质检门禁决定，这里只关心文章没有发布。
        }

        $this->assertSame('draft', $article->fresh()->status);
    }

    public function test_the_api_refuses_an_ordinary_administrator_and_reports_that_the_exit_is_unavailable(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $url = "/api/v1/articles/{$article->id}/ai-quality/override";
        $token = $admin->createToken('release', ['articles:publish'])->plainTextToken;
        $body = ['reason' => '已逐条核对客户提供的盖章材料'];

        $this->withToken($token)->postJson($url, $body, ['X-Idempotency-Key' => 'refused-1'])
            ->assertStatus(409)->assertJsonPath('error.details.elevated_release_available', false);
        $this->withToken($token)->postJson($url, $body + ['elevated' => true, 'acknowledge_risk' => true, 'publish' => true], ['X-Idempotency-Key' => 'refused-2'])
            ->assertForbidden()->assertJsonPath('error.details.reason_code', 'quality_refused_release_super_admin_required');

        $this->assertSame([0, 'draft'], [ArticleAiQualityRelease::query()->count(), $article->fresh()->status]);
    }

    public function test_an_unavailable_inspection_configuration_has_an_administrator_exit(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        AiModel::query()->update(['status' => 'inactive']);

        $this->actingAs($admin, 'admin')->get(route('admin.articles.edit', ['articleId' => $article->id]))
            ->assertOk()->assertSee('data-release-level="elevated"', false);
        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1])
            ->assertSessionHasNoErrors();

        $this->assertSame('published', $article->fresh()->status);
        $this->assertSame('ai_quality_config_unavailable', ArticleAiQualityRelease::query()->sole()->blocker_code);
    }

    public function test_elevated_release_requires_acknowledgement_and_a_longer_reason(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);

        $this->release($admin, $article, ['ai_quality_release_elevated' => 1])->assertSessionHasErrors('ai_quality_release_acknowledge');
        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'ai_quality_override_reason' => '已核对'.'完成'])->assertSessionHasErrors();
        $this->release($admin, $article)->assertSessionHasErrors();

        $this->assertSame(0, ArticleAiQualityRelease::query()->count());
        $this->assertSame('draft', $article->fresh()->status);
    }

    public function test_staff_cannot_release_blocked_results_and_clients_cannot_release_at_all(): void
    {
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $payload = ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1];

        $this->release($this->member($article, 'staff'), $article, $payload)->assertSessionHasErrors();
        $this->assertSame(__('article_quality_flow.errors.refused_forbidden'), session('errors')->first());
        $this->release($this->member($article, 'client'), $article, $payload)->assertForbidden();

        $this->assertSame(0, ArticleAiQualityRelease::query()->count());
        $this->assertSame('draft', $article->fresh()->status);
        $this->assertDatabaseHas('ai_quality_audit_events', ['event_type' => 'article_quality_decision_authorization_denied', 'article_id' => $article->id]);
    }

    public function test_staff_can_release_a_reviewable_result_and_publish_in_one_step(): void
    {
        $article = $this->article();
        $check = $this->check($article, ['decision' => 'needs_review', 'score' => 78]);

        $this->release($this->member($article, 'staff'), $article, ['publish_after_release' => 1])->assertSessionHasNoErrors();

        $this->assertSame('published', $article->fresh()->status);
        $this->assertTrue((bool) $check->fresh()->is_overridden);
    }

    public function test_a_project_scoped_admin_cannot_release_an_article_of_another_project(): void
    {
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $this->member($article, 'staff');
        $outsider = $this->admin();
        $outsider->forceFill(['project_scope_mode' => 'assigned'])->save();
        app(ProjectService::class)->createProject($this->admin('super_admin'), ['name' => '其他项目', 'member_ids' => [$outsider->id]]);

        $response = $this->release($outsider->fresh(), $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1]);

        $this->assertContains($response->status(), [403, 404]);
        $this->assertSame(0, ArticleAiQualityRelease::query()->count());
        $this->assertSame('draft', $article->fresh()->status);
    }

    public function test_a_release_is_refused_when_the_text_or_result_changed_after_the_page_was_opened(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article();
        $seen = $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $payload = ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1];
        $version = (int) $article->fresh()->workflow_version;
        $latest = $this->check($article, ['decision' => 'blocked', 'score' => 20], true);

        $this->release($admin, $article, $payload + ['workflow_version' => $version, 'ai_quality_check_id' => $seen->id])->assertSessionHasErrors();
        $this->release($admin, $article, $payload + ['workflow_version' => $version + 1, 'ai_quality_check_id' => $latest->id])->assertSessionHasErrors();
        $this->assertSame(0, ArticleAiQualityRelease::query()->count());

        $this->release($admin, $article, $payload + ['workflow_version' => $version, 'ai_quality_check_id' => $latest->id])->assertSessionHasNoErrors();
        $this->assertSame('published', $article->fresh()->status);
    }

    public function test_a_stale_workflow_version_cannot_publish_with_a_release(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $version = (int) $article->fresh()->workflow_version;
        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1])->assertSessionHasNoErrors();

        try {
            app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id, expectedVersion: $version + 1);
            $this->fail('a stale version must be refused');
        } catch (RuntimeException $exception) {
            $this->assertSame('workflow_version_conflict', $exception->getMessage());
        }
        $this->assertSame('draft', $article->fresh()->status);
    }

    public function test_hosted_task_release_still_requires_a_super_administrator(): void
    {
        $article = $this->article();
        $this->hosted($article);
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);

        $payload = ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1];

        $this->release($this->admin(), $article, $payload)->assertSessionHasErrors();
        $this->assertSame(0, ArticleAiQualityRelease::query()->count());

        $this->release($this->admin('super_admin'), $article, $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, ArticleAiQualityRelease::query()->count());
    }

    public function test_a_release_is_refused_without_a_reason_on_the_page_and_the_api(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $payload = ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1];
        foreach (['', '      '] as $index => $reason) {
            $this->release($admin, $article, $payload + ['ai_quality_override_reason' => $reason])->assertSessionHasErrors('ai_quality_override_reason');
            $this->withToken($admin->createToken('no-reason', ['articles:publish'])->plainTextToken)
                ->postJson("/api/v1/articles/{$article->id}/ai-quality/override", ['reason' => $reason, 'elevated' => true, 'acknowledge_risk' => true, 'publish' => true], ['X-Idempotency-Key' => 'no-reason-'.$index])
                ->assertStatus(422);
        }

        $this->assertSame(0, ArticleAiQualityRelease::query()->count());
        $this->assertSame('draft', $article->fresh()->status);
    }

    public function test_a_release_never_opens_a_deterministic_risk_block(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article(['content' => '包含违禁词语的正文。']);
        SensitiveWord::query()->create(['word' => '违禁词语', 'severity' => 'blocked']);
        app(ArticleRiskScanner::class)->record($article->fresh(), 'test');
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);

        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1]);

        $this->assertSame('draft', $article->fresh()->status);
        $this->assertContains('risk_blocked', app(ArticlePublicationEligibilityService::class)->evaluate($article->fresh())['blocking_reasons']);
        $this->expectException(ArticleRiskGateException::class);
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id, '已核实并承担责任');
    }

    public function test_the_assistant_follows_the_same_release_rules_and_cannot_release_by_itself(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $assistant = app(Phase2ContentCapabilities::class);
        $scope = app(ProjectContextResolver::class)->fullAuthorizedScope($admin);
        $publish = fn (): array => $assistant->invoke($admin, $scope, 'geoflow_articles', 'publish', ['article_id' => $article->id]);

        try {
            $publish();
            $this->fail('the assistant must not publish a blocked article');
        } catch (ApiException $exception) {
            $this->assertSame('article_ai_quality_blocked', $exception->getErrorCode());
        }
        foreach (['override', 'release', 'force_release'] as $action) {
            try {
                $assistant->invoke($admin, $scope, 'geoflow_article_quality', $action, ['article_id' => $article->id, 'reason' => '已逐条核对客户提供的盖章材料']);
                $this->fail('the assistant must not offer '.$action);
            } catch (InvalidArgumentException) {
                $this->assertSame(0, ArticleAiQualityRelease::query()->count());
            }
        }

        $this->release($this->admin('super_admin'), $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1])->assertSessionHasNoErrors();
        $publish();
        $this->assertSame('published', $article->fresh()->status);
    }

    public function test_api_release_follows_the_page_rules_for_hosted_articles(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $this->hosted($article);
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);

        $this->withToken($admin->createToken('hosted', ['articles:publish'])->plainTextToken)
            ->postJson("/api/v1/articles/{$article->id}/ai-quality/override", ['reason' => '已逐条核对客户提供的盖章材料', 'elevated' => true, 'acknowledge_risk' => true], ['X-Idempotency-Key' => 'hosted-1'])
            ->assertForbidden();

        $this->assertSame(0, ArticleAiQualityRelease::query()->count());
    }

    public function test_automatic_publishing_never_uses_a_human_release(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article(['publication_intent' => 'scheduled']);
        $check = $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, ArticleAiQualityRelease::query()->count());

        foreach (['worker_publish', 'ai_quality_passed', 'published_content_update', 'distribution_enqueue', 'unknown_future_trigger'] as $trigger) {
            try {
                app(ArticleAiQualityGate::class)->check($article->fresh(), $trigger);
                $this->fail($trigger.' must not honour a human release');
            } catch (ArticleAiQualityGateException $exception) {
                $this->assertSame('article_ai_quality_blocked', $exception->getErrorCode());
            }
        }
        $workflow = app(ArticlePublicationEligibilityService::class)->evaluate($article->fresh());
        $this->assertFalse($workflow['can_publish']);
        $this->assertContains('quality_release_manual_only', $workflow['blocking_reasons']);
        $this->assertNull(ArticleAiQualityRelease::query()->sole()->used_at);

        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);
        $this->assertSame('published', $article->fresh()->status);
        $this->assertSame('blocked', $check->fresh()->decision);
    }

    public function test_a_release_covers_only_the_released_text(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1])->assertSessionHasNoErrors();

        $this->save($admin, $article->fresh(), ['content' => '放行之后又改写的正文。'])->assertSessionHasNoErrors();
        $this->check($article->fresh(), ['decision' => 'blocked', 'score' => 30]);

        $this->expectException(ArticleAiQualityGateException::class);
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);
    }

    public function test_a_knowledge_change_keeps_the_human_decision_on_unchanged_text(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $this->check($article, ['decision' => 'needs_review', 'score' => 78, 'issues' => [$this->issue('待检查正文')]]);
        $this->release($admin, $article)->assertSessionHasNoErrors();
        KnowledgeBase::query()->firstOrFail()->update(['content' => '更新后的知识库内容。', 'ai_quality_content_hash' => str_repeat('c', 64)]);

        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);

        $this->assertSame('published', $article->fresh()->status);
        $this->assertSame(1, $article->aiQualityChecks()->count(), '人工决定有效时不应重复消耗质检');
    }

    public function test_a_new_problem_after_recheck_requires_confirmation_again(): void
    {
        $admin = $this->admin();
        $article = $this->article();
        $this->check($article, ['decision' => 'needs_review', 'score' => 78, 'issues' => [$this->issue('待检查正文')]]);
        $this->release($admin, $article)->assertSessionHasNoErrors();
        $ledger = app(ArticleAiQualityReleaseLedger::class);

        $same = $this->check($article, ['decision' => 'needs_review', 'score' => 78, 'issues' => [$this->issue('待检查正文')]], true);
        $this->assertNotNull($ledger->usable($article->fresh(), $same));
        $worse = $this->check($article, ['decision' => 'needs_review', 'score' => 78, 'issues' => [$this->issue('待检查正文', 'high')]], true);
        $this->assertNull($ledger->usable($article->fresh(), $worse));
        $this->actingAs($admin, 'admin')->get(route('admin.articles.edit', ['articleId' => $article->id]))
            ->assertOk()
            ->assertSee(__('article_quality_flow.release.previous_reason'))
            ->assertSee('已逐条核对客户提供的盖章材料');
    }

    public function test_an_edit_that_adds_no_new_problem_reuses_the_reviewer_release_with_its_own_record(): void
    {
        $admin = $this->admin();
        $article = $this->article(['content' => '服务覆盖三十个城市。其他说明。']);
        $this->check($article, ['decision' => 'needs_review', 'score' => 78, 'issues' => [$this->issue('服务覆盖三十个城市')]]);
        $this->release($admin, $article)->assertSessionHasNoErrors();
        $this->save($admin, $article->fresh(), ['content' => '服务覆盖三十个城市。补充一句说明。'])->assertSessionHasNoErrors();
        $this->check($article->fresh(), ['decision' => 'needs_review', 'score' => 80, 'issues' => [$this->issue('服务覆盖三十个城市')]]);

        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);

        $this->assertSame('published', $article->fresh()->status);
        $carried = ArticleAiQualityRelease::query()->latest('id')->firstOrFail();
        $this->assertNotNull($carried->carried_from_id);
        $this->assertSame($admin->id, $carried->admin_id);
    }

    public function test_an_elevated_release_never_follows_an_edit(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 78, 'issues' => [$this->issue('待检查正文', 'critical')]]);
        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1])->assertSessionHasNoErrors();
        $this->save($admin, $article->fresh(), ['content' => '待检查正文。补充说明。'])->assertSessionHasNoErrors();
        $this->check($article->fresh(), ['decision' => 'needs_review', 'score' => 78, 'issues' => [$this->issue('待检查正文')]]);

        $this->expectException(ArticleAiQualityGateException::class);
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);
    }

    public function test_rejecting_the_article_revokes_its_release(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1])->assertSessionHasNoErrors();
        $workflow = app(ArticleWorkflowTransitionService::class);

        $workflow->humanAction($article->fresh(), 'reject', $admin->id);
        $workflow->humanAction($article->fresh(), 'approve', $admin->id);

        $this->assertSame('review_reject', ArticleAiQualityRelease::query()->sole()->revoked_reason);
        $this->expectException(ArticleAiQualityGateException::class);
        $workflow->humanAction($article->fresh(), 'publish', $admin->id);
    }

    public function test_a_release_does_not_bypass_manual_review(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article([], ['need_review' => 1]);
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);

        $this->release($admin, $article, ['ai_quality_release_elevated' => 1, 'ai_quality_release_acknowledge' => 1, 'publish_after_release' => 1])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('message', __('article_quality_flow.saved.waiting_review'));

        $this->assertSame('draft', $article->fresh()->status);
        $this->assertSame('immediate', $article->fresh()->publication_intent);
        $this->expectExceptionObject(new RuntimeException('article_not_publishable'));
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);
    }

    public function test_a_release_continues_a_publish_request_that_was_already_waiting(): void
    {
        $admin = $this->admin();
        $article = $this->article(['publication_intent' => 'immediate']);
        $this->check($article, ['decision' => 'needs_review', 'score' => 78]);

        $this->release($admin, $article)->assertSessionHasNoErrors();

        $this->assertSame('published', $article->fresh()->status);
    }

    public function test_a_failed_optimization_no_longer_traps_a_reviewable_article(): void
    {
        $article = $this->article();
        $admin = $this->member($article, 'staff');
        $check = $this->check($article, ['decision' => 'needs_review', 'score' => 78]);
        $this->optimization($article, $check, 'failed');

        $this->release($admin, $article, ['publish_after_release' => 1])->assertSessionHasNoErrors();

        $this->assertSame('published', $article->fresh()->status);
    }

    public function test_an_unavailable_optimization_capability_does_not_block_a_human_but_still_holds_automatic_publishing(): void
    {
        $admin = $this->admin();
        config()->set('geoflow.ai_quality_optimization_enabled', false);
        $article = $this->article(['publication_intent' => 'scheduled'], ['ai_quality_auto_optimize_enabled' => true, 'ai_quality_optimization_level' => 'excellent_90']);
        $this->check($article, ['decision' => 'passed', 'score' => 86]);
        try {
            app(ArticleAiQualityGate::class)->check($article->fresh(), 'worker_publish');
            $this->fail('automatic publishing must still reach the optimization target');
        } catch (ArticleAiQualityGateException $exception) {
            $this->assertSame('optimization_capability_unavailable', $exception->getErrorCode());
        }

        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);

        $this->assertSame('published', $article->fresh()->status);
        $this->assertNotNull(app(ArticleAiQualityGate::class)->check($article->fresh(), 'distribution_enqueue'));
    }

    public function test_automatic_publishing_without_the_optimization_capability_needs_the_target_score(): void
    {
        config()->set('geoflow.ai_quality_optimization_enabled', false);
        foreach ([89 => false, 90 => true] as $score => $allowed) {
            $article = $this->article(['publication_intent' => 'scheduled'], ['ai_quality_auto_optimize_enabled' => true, 'ai_quality_optimization_level' => 'excellent_90']);
            $this->check($article, ['decision' => 'passed', 'score' => $score]);
            foreach (['worker_publish', 'ai_quality_passed'] as $trigger) {
                try {
                    app(ArticleAiQualityGate::class)->check($article->fresh(), $trigger);
                    $this->assertTrue($allowed, $score.' '.$trigger);
                } catch (ArticleAiQualityGateException $exception) {
                    $this->assertFalse($allowed, $score.' '.$trigger);
                    $this->assertSame('optimization_capability_unavailable', $exception->getErrorCode());
                }
            }
            $this->assertSame(! $allowed, in_array('optimization_capability_unavailable', app(ArticlePublicationEligibilityService::class)->evaluate($article->fresh())['blocking_reasons'], true));
        }
    }

    public function test_hosted_articles_keep_the_previous_rule_when_the_optimization_capability_is_off(): void
    {
        config()->set('geoflow.ai_quality_optimization_enabled', false);
        $article = $this->article(['publication_intent' => 'scheduled'], ['ai_quality_auto_optimize_enabled' => true, 'ai_quality_optimization_level' => 'excellent_90']);
        $this->hosted($article);
        $this->check($article, ['decision' => 'passed', 'score' => 99]);

        foreach (['worker_publish', 'ai_quality_passed', 'manual_publish', 'distribution_enqueue', 'hosted_site_allocate'] as $trigger) {
            try {
                app(ArticleAiQualityGate::class)->check($article->fresh(), $trigger);
                $this->fail($trigger.' must stay on hold for hosted articles');
            } catch (ArticleAiQualityGateException $exception) {
                $this->assertSame('optimization_capability_unavailable', $exception->getErrorCode());
            }
        }

        $this->release($this->admin(), $article)->assertSessionHasErrors();
        $this->release($this->admin('super_admin'), $article)->assertSessionHasNoErrors();
        $this->assertNotNull(app(ArticleAiQualityGate::class)->check($article->fresh(), 'manual_publish'));
    }

    public function test_api_release_supports_the_administrator_exit_and_requires_explicit_acknowledgement(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);
        $token = $admin->createToken('release', ['articles:publish'])->plainTextToken;
        $url = "/api/v1/articles/{$article->id}/ai-quality/override";
        $body = ['reason' => '已逐条核对客户提供的盖章材料', 'elevated' => true];

        $this->withToken($token)->postJson($url, $body, ['X-Idempotency-Key' => 'release-1'])->assertStatus(422);
        $this->withToken($token)->postJson($url, ['reason' => $body['reason']], ['X-Idempotency-Key' => 'release-2'])
            ->assertStatus(409)->assertJsonPath('error.details.elevated_release_available', true);
        $this->withToken($token)->postJson($url, $body + ['acknowledge_risk' => true, 'publish' => true], ['X-Idempotency-Key' => 'release-3'])
            ->assertOk()->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.workflow.next_actions', []);

        $this->assertNotNull(ArticleAiQualityRelease::query()->sole()->api_token_id);
    }

    public function test_api_whitespace_patch_keeps_the_inspection_result(): void
    {
        $admin = $this->admin();
        $article = $this->article(['content' => '第一段。 第二段。']);
        $check = $this->check($article, ['decision' => 'passed', 'score' => 96]);

        $this->withToken($admin->createToken('patch', ['articles:write'])->plainTextToken)
            ->patchJson("/api/v1/articles/{$article->id}", ['content' => "第一段。\n\n第二段。"], ['X-Idempotency-Key' => 'patch-1'])
            ->assertOk();

        $this->assertSame("第一段。\n\n第二段。", $article->fresh()->content);
        $this->assertSame('completed', $check->fresh()->status);
    }

    public function test_results_from_the_previous_decision_version_stay_usable_after_upgrade(): void
    {
        $article = $this->article(['publication_intent' => 'scheduled']);
        $check = $this->check($article, ['decision' => 'passed', 'score' => 96]);
        $inspection = app(ArticleAiQualityInspectionService::class);
        $selection = app(ArticleAiQualityVersionPolicy::class)->selection($article->id);
        $selection['algorithm_version'] = str_replace('score-release-2', 'score-release-1', $selection['algorithm_version']);
        $policy = app(ArticleAiQualityPolicyResolver::class)->resolve($article->fresh());
        $check->forceFill([
            'algorithm_version' => $selection['algorithm_version'],
            'input_fingerprint' => $inspection->currentFingerprint($article->fresh(), $policy, $inspection->rules(), $selection),
        ])->save();

        $this->assertTrue(app(ArticleAiQualityGate::class)->check($article->fresh(), 'worker_publish')->is($check));
        $this->assertSame(1, $article->aiQualityChecks()->count());
    }

    public function test_every_blocking_reason_has_an_exit_and_text_in_every_language(): void
    {
        $actions = array_unique(array_merge(...array_values(ArticlePublicationExitMatrix::ACTIONS)));
        foreach (['zh_CN', 'zh_TW', 'en', 'ja', 'es', 'pt_BR', 'ru'] as $locale) {
            foreach (ArticlePublicationExitMatrix::ACTIONS as $reason => $exits) {
                $this->assertNotSame([], $exits, $reason);
                $this->assertTrue(app('translator')->hasForLocale('article_workflow.blocking.'.$reason, $locale), $locale.' '.$reason);
            }
            foreach ($actions as $action) {
                $this->assertTrue(app('translator')->hasForLocale('article_quality_flow.next.'.$action, $locale), $locale.' '.$action);
            }
        }
        foreach (ArticleAiOptimizationRun::ACTIVE_STATUSES as $status) {
            $this->assertArrayHasKey('optimization_'.$status, ArticlePublicationExitMatrix::ACTIONS);
        }
    }

    public function test_the_edit_page_and_list_show_the_reason_and_the_next_step(): void
    {
        $admin = $this->admin('super_admin');
        $article = $this->article();
        $this->check($article, ['decision' => 'blocked', 'score' => 30]);

        $this->actingAs($admin, 'admin')->get(route('admin.articles.edit', ['articleId' => $article->id]))
            ->assertOk()
            ->assertSee('data-publication-flow', false)
            ->assertSee('data-blocking-reason="ai_quality_blocked"', false)
            ->assertSee(__('article_quality_flow.next.super_admin_release'))
            ->assertSee('data-release-level="elevated"', false)
            ->assertSee('name="ai_quality_release_acknowledge"', false);
        $this->actingAs($this->member($article, 'staff'), 'admin')->get(route('admin.articles.edit', ['articleId' => $article->id]))
            ->assertOk()
            ->assertSee(__('article_quality_flow.release.refused_no_permission'))
            ->assertDontSee('name="ai_quality_release_acknowledge"', false);
        $this->actingAs($this->admin(), 'admin')->get(route('admin.articles.edit', ['articleId' => $article->id]))
            ->assertOk()
            ->assertSee(__('article_quality_flow.release.refused_no_permission'))
            ->assertDontSee('name="ai_quality_release_acknowledge"', false);
        $this->actingAs($admin, 'admin')->get(route('admin.articles.index'))
            ->assertOk()->assertSee('data-next-action', false);
    }

    private function admin(string $role = 'admin'): Admin
    {
        return Admin::query()->create(['username' => 'flow-'.uniqid(), 'password' => 'secret', 'role' => $role, 'status' => 'active']);
    }

    private function setReleaseLine(Article $article, int $line, Admin $by): void
    {
        app(TaskLifecycleService::class)->updateTask($article->task_id, ['ai_quality_manual_override_min_score' => $line], $by->canManageProtectedWorkflows(), $by->id);
    }

    private function refusal(Article $article): ?ArticleAiQualityCheck
    {
        return app(ArticleAiQualityReleaseLedger::class)->standingRefusal($article->fresh());
    }

    private function assertPublishRefused(Article $article, Admin $admin, string $code = 'article_ai_quality_blocked'): void
    {
        try {
            app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'publish', $admin->id);
            $this->fail('被禁止的正文不应能发布');
        } catch (ArticleAiQualityGateException $exception) {
            $this->assertSame($code, $exception->getErrorCode());
            $this->assertNotSame('published', $article->fresh()->status);
        }
    }

    private function assertDeliveryRefused(Article $article): void
    {
        try {
            app(ArticleAiQualityGate::class)->check($article->fresh(), 'distribution_send');
            $this->fail('被禁止的正文不应继续交付');
        } catch (ArticleAiQualityGateException $exception) {
            $this->assertSame('article_ai_quality_blocked', $exception->getErrorCode());
        }
    }

    private function citySubsite(): CitySubsite
    {
        app(ChinaRegionImportService::class)->import();
        app(ProjectService::class)->ensureDefaultProject();
        $manager = app(CitySubsiteManagerService::class);
        $config = $manager->getOrCreatePrimaryConfig($this->admin('super_admin')->id);
        $config->forceFill(['enabled' => true, 'root_domain' => 'city.test', 'rollout_mode' => CitySubsiteConfig::ROLLOUT_IMMEDIATE])->save();
        $manager->bindRegions($config, ['320500']);

        return CitySubsite::query()->where('region_adcode', '320500')->firstOrFail();
    }

    private function hosted(Article $article): void
    {
        $channel = DistributionChannel::query()->create([
            'name' => '托管站', 'domain' => 'https://hosted.example.test', 'endpoint_url' => 'https://hosted.example.test',
            'channel_type' => DistributionChannel::TYPE_HOSTED_SITE, 'status' => 'active',
        ]);
        $article->task->distributionChannels()->attach($channel->id);
    }

    /** 员工和客户只能访问所属项目，因此把文章放进他们参与的项目。 */
    private function member(Article $article, string $role): Admin
    {
        $member = $this->admin($role);
        $project = app(ProjectService::class)->createProject($this->admin('super_admin'), ['name' => '流程项目 '.uniqid(), 'member_ids' => [$member->id]]);
        Article::query()->whereKey($article->id)->update(['project_id' => $project->id]);
        Task::query()->whereKey($article->task_id)->update(['project_id' => $project->id]);

        return $member;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $taskAttributes
     */
    private function article(array $attributes = [], array $taskAttributes = []): Article
    {
        $model = AiModel::query()->create([
            'name' => '流程质检模型', 'version' => '1', 'api_key' => 'test', 'model_id' => 'flow-quality',
            'api_url' => 'https://example.test', 'model_type' => 'chat', 'status' => 'active',
        ]);
        $knowledge = KnowledgeBase::query()->create(['name' => '流程知识库', 'content' => '待检查正文的核验依据。']);
        $task = Task::query()->create($taskAttributes + [
            'name' => '流程任务', 'status' => 'active', 'schedule_enabled' => 1, 'need_review' => 0,
            'ai_model_id' => $model->id, 'ai_quality_enabled' => true,
            'ai_quality_prompt_id' => Prompt::query()->where('system_key', 'article_quality.cn_ads_knowledge.v1')->firstOrFail()->id,
            'ai_quality_pass_score' => 85, 'ai_quality_manual_override_min_score' => 70,
        ]);
        $task->knowledgeBases()->sync([$knowledge->id => ['sort_order' => 0]]);
        $article = Article::query()->create($attributes + [
            'title' => '流程文章', 'slug' => 'flow-'.uniqid(), 'content' => '待检查正文。', 'excerpt' => '摘要',
            'category_id' => Category::query()->create(['name' => '流程', 'slug' => uniqid('flow-')])->id,
            'author_id' => Author::query()->create(['name' => '流程作者'])->id,
            'task_id' => $task->id, 'status' => 'draft', 'review_status' => 'pending', 'publication_intent' => 'hold',
        ])->fresh();
        app(ArticleRiskScanner::class)->record($article, 'test');

        return $article;
    }

    /** @param array<string, mixed> $state */
    private function check(Article $article, array $state, bool $force = false): ArticleAiQualityCheck
    {
        $check = app(ArticleAiQualityInspectionService::class)->createOrReuse($article->fresh(), dispatch: false, force: $force);
        $check->forceFill($state + [
            'status' => 'completed', 'decision' => 'passed', 'score' => 96, 'issues' => [], 'uncertainties' => [], 'gate_reasons' => [],
            'active_dedupe_key' => null, 'finished_at' => now(),
        ])->save();

        return $check->fresh();
    }

    /** @return array<string, mixed> 四个已核实的高级别问题，得分 70，结论只随分数线变化 */
    private function scored(int $passScore, int $overrideMinimum): array
    {
        $issues = array_map(static fn (int $index): array => [
            'code' => 'ad_false_or_misleading', 'severity' => 'high', 'field' => 'content', 'quote' => '待检查正文'.$index,
            'legal_refs' => ['L1'], 'knowledge_refs' => [], 'quote_verified' => true, 'references_valid' => true,
        ], range(1, 4));
        $score = app(ArticleAiQualityScorer::class)->score(
            ['issues' => $issues, 'uncertainties' => [], 'knowledge_coverage' => 'sufficient', 'truncated_issue_count' => 0], $passScore, $overrideMinimum,
        );

        return array_intersect_key($score, array_flip(['decision', 'score', 'issues', 'uncertainties', 'dimension_scores', 'gate_reasons']))
            + ['knowledge_coverage' => 'sufficient', 'truncated_issue_count' => 0, 'scoring_version' => 'v1', 'pass_score' => $passScore, 'manual_override_min_score' => $overrideMinimum];
    }

    /** @param array<string, mixed> $state */
    private function recalculated(Article $article, ArticleAiQualityCheck $source, array $state): ArticleAiQualityCheck
    {
        $check = $this->check($article, $state, true);
        $check->forceFill(['execution_meta' => ['threshold_recalculation' => ['source_check_id' => $source->id]] + (array) $check->execution_meta])->save();

        return $check;
    }

    /** @return array<string, mixed> */
    private function sampledPass(): array
    {
        return ['inspection_scope' => 'fallback_sampled', 'coverage_meta' => [
            'algorithm_version' => ArticleAiQualitySampleBuilder::ALGORITHM_VERSION, 'checked_chars' => 6, 'total_chars' => 6,
            'mandatory_claims_total' => 0, 'mandatory_claims_covered' => 0, 'mandatory_overflow' => false,
            'regions_covered' => ['front', 'middle', 'back'], 'safe_for_auto_release' => true,
        ]];
    }

    private function moveToTaskWithoutInspection(Article $article): void
    {
        $task = Task::query()->create([
            'name' => '未开启质检', 'status' => 'active', 'schedule_enabled' => 1, 'need_review' => 0, 'ai_quality_enabled' => false,
            'ai_model_id' => $article->task->ai_model_id, 'project_id' => $article->task->fresh()->project_id,
        ]);
        $this->withToken($this->admin()->createToken('move', ['articles:write', 'articles:publish'])->plainTextToken)->patchJson("/api/v1/articles/{$article->id}", [
            'task_id' => $task->id, 'config_version' => max(1, (int) $article->fresh()->ai_quality_policy_version),
        ], ['X-Idempotency-Key' => 'move-task'])->assertOk();
        $this->assertSame($task->id, $article->fresh()->task_id);
    }

    /** @return array<string, mixed> */
    private function issue(string $quote, string $severity = 'medium'): array
    {
        return ['code' => 'unsupported_claim', 'severity' => $severity, 'field' => 'content', 'quote' => $quote];
    }

    private function approve(Article $article, Admin $admin): void
    {
        app(ArticleWorkflowTransitionService::class)->humanAction($article->fresh(), 'approve', $admin->id);
    }

    private function optimization(Article $article, ArticleAiQualityCheck $check, string $status): void
    {
        ArticleAiOptimizationRun::query()->create([
            'article_id' => $article->id, 'task_id' => $article->task_id, 'source_check_id' => $check->id, 'request_key' => (string) Str::uuid(),
            'trigger' => 'admin_manual', 'strategy' => 'excellent_90', 'target_score' => 90, 'max_rounds' => 2, 'status' => $status,
            'base_article_hash' => str_repeat('a', 64), 'policy_hash' => str_repeat('b', 64), 'finished_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function save(Admin $admin, Article $article, array $overrides = []): TestResponse
    {
        $article = $article->fresh();

        return $this->actingAs($admin, 'admin')->put(route('admin.articles.update', ['articleId' => $article->id]), $overrides + [
            'title' => $article->title, 'content' => $article->content, 'excerpt' => $article->excerpt ?? '',
            'keywords' => $article->keywords ?? '', 'meta_description' => $article->meta_description ?? '',
            'category_id' => $article->category_id, 'author_id' => $article->author_id,
            'status' => 'keep', 'review_status' => 'keep', 'workflow_version' => (int) $article->workflow_version,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function release(Admin $admin, Article $article, array $overrides = []): TestResponse
    {
        return $this->actingAs($admin, 'admin')->post(
            route('admin.articles.ai-quality.override', ['articleId' => $article->id]),
            $overrides + ['ai_quality_override_reason' => '已逐条核对客户提供的盖章材料'],
        );
    }
}
