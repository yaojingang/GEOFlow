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
use App\Models\DistributionChannel;
use App\Models\KnowledgeBase;
use App\Models\Prompt;
use App\Models\SensitiveWord;
use App\Models\Task;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectService;
use App\Services\AiWorkspace\Harness\Phase2ContentCapabilities;
use App\Services\GeoFlow\ArticleAiQualityGate;
use App\Services\GeoFlow\ArticleAiQualityInspectionService;
use App\Services\GeoFlow\ArticleAiQualityPolicyResolver;
use App\Services\GeoFlow\ArticleAiQualityReleaseLedger;
use App\Services\GeoFlow\ArticleAiQualityReleaseService;
use App\Services\GeoFlow\ArticleAiQualityVersionPolicy;
use App\Services\GeoFlow\ArticlePublicationEligibilityService;
use App\Services\GeoFlow\ArticlePublicationExitMatrix;
use App\Services\GeoFlow\ArticleRiskScanner;
use App\Services\GeoFlow\ArticleWorkflowTransitionService;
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
