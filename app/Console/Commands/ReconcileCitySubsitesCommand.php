<?php

namespace App\Console\Commands;

use App\Services\CitySubsites\CitySubsiteRolloutService;
use Illuminate\Console\Command;

class ReconcileCitySubsitesCommand extends Command
{
    protected $signature = 'geoflow:reconcile-city-subsites {--limit=500 : Max subsites per run}';

    protected $description = 'Reconcile city subsite article/topic counters and promote warming subsites ready for indexing';

    public function handle(CitySubsiteRolloutService $rollout): int
    {
        $result = $rollout->reconcile(max(1, (int) $this->option('limit')));
        $this->info(sprintf(
            'City subsites reconciled: %d counters updated, %d warming subsites promoted to online/index.',
            $result['reconciled'],
            $result['promoted'],
        ));

        return self::SUCCESS;
    }
}
