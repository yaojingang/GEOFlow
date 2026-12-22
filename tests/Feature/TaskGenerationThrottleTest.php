<?php

namespace Tests\Feature;

use App\Services\GeoFlow\TaskGenerationThrottle;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class TaskGenerationThrottleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config()->set('geoflow.task_generation.model_concurrency', 8);
        $this->travelTo(now()->startOfSecond());
    }

    public function test_rate_limits_honour_retry_after_and_halve_concurrency(): void
    {
        $throttle = app(TaskGenerationThrottle::class);
        $this->assertSame(8, $throttle->allowedConcurrency(1));

        $wait = $throttle->recordThrottled(1, 40);

        $this->assertGreaterThanOrEqual(40, $wait);
        $this->assertLessThanOrEqual(50, $wait);
        $this->assertSame(0, $throttle->allowedConcurrency(1));
        $this->assertSame(8, $throttle->allowedConcurrency(2), 'Other models must not be affected.');

        $this->travel($wait + 1)->seconds();
        $this->assertSame(4, $throttle->allowedConcurrency(1));
    }

    public function test_simultaneous_rejections_are_punished_once_and_repeated_ones_back_off_longer(): void
    {
        $throttle = app(TaskGenerationThrottle::class);
        $first = $throttle->recordThrottled(1);
        for ($i = 0; $i < 7; $i++) {
            $throttle->recordThrottled(1);
        }
        $this->assertSame($first, $throttle->cooldownSeconds(1));

        $waits = [$first];
        for ($i = 0; $i < 8; $i++) {
            $this->travel($throttle->cooldownSeconds(1) + 1)->seconds();
            $waits[] = $throttle->recordThrottled(1);
        }

        $this->assertGreaterThanOrEqual(30, $waits[1]);
        $this->assertGreaterThanOrEqual(60, $waits[2]);
        $this->assertGreaterThanOrEqual(300, max($waits));
        $this->assertLessThanOrEqual(375, max($waits), 'A recovered provider is retried within a few minutes.');
        $this->travel($throttle->cooldownSeconds(1) + 1)->seconds();
        $this->assertSame(1, $throttle->allowedConcurrency(1));
    }

    public function test_a_late_success_does_not_end_an_active_cooldown(): void
    {
        $throttle = app(TaskGenerationThrottle::class);
        $wait = $throttle->recordThrottled(1, 40);

        $throttle->recordSuccess(1);

        $this->assertSame($wait, $throttle->cooldownSeconds(1));
    }

    public function test_successes_restore_concurrency_gradually(): void
    {
        $throttle = app(TaskGenerationThrottle::class);
        $this->travel($throttle->recordThrottled(1) + 1)->seconds();
        $this->assertSame(4, $throttle->allowedConcurrency(1));

        for ($i = 0; $i < 3; $i++) {
            $throttle->recordSuccess(1);
        }
        $this->assertSame(4, $throttle->allowedConcurrency(1));
        $throttle->recordSuccess(1);
        $this->assertSame(5, $throttle->allowedConcurrency(1));

        for ($i = 0; $i < 5 + 6 + 20; $i++) {
            $throttle->recordSuccess(1);
        }
        $this->assertSame(7, $throttle->allowedConcurrency(1), 'The rejected level is not tried again right away.');

        $this->travel(601)->seconds();
        for ($i = 0; $i < 7; $i++) {
            $throttle->recordSuccess(1);
        }
        $this->assertSame(8, $throttle->allowedConcurrency(1));
    }

    public function test_concurrency_settles_at_the_provider_limit_instead_of_probing_it_repeatedly(): void
    {
        $throttle = app(TaskGenerationThrottle::class);
        $providerLimit = 2;
        $rejections = 0;
        for ($round = 0; $round < 40; $round++) {
            $this->travel($throttle->cooldownSeconds(1) + 1)->seconds();
            $allowed = $throttle->allowedConcurrency(1);
            for ($i = 0; $i < min($allowed, $providerLimit); $i++) {
                $throttle->recordSuccess(1);
            }
            if ($allowed > $providerLimit) {
                $throttle->recordThrottled(1, 5);
                $rejections++;
            }
        }

        $this->assertLessThanOrEqual(4, $rejections);
        $this->assertSame($providerLimit, $throttle->allowedConcurrency(1));
    }

    public function test_circuit_opens_only_after_consecutive_provider_failures(): void
    {
        $throttle = app(TaskGenerationThrottle::class);
        for ($i = 0; $i < 4; $i++) {
            $throttle->recordProviderFailure(1);
        }
        $throttle->recordSuccess(1);
        for ($i = 0; $i < 4; $i++) {
            $throttle->recordProviderFailure(1);
        }
        $this->assertSame(0, $throttle->cooldownSeconds(1));

        $throttle->recordProviderFailure(1);

        $this->assertGreaterThanOrEqual(60, $throttle->cooldownSeconds(1));
        $this->assertSame(0, $throttle->allowedConcurrency(1));
    }
}
