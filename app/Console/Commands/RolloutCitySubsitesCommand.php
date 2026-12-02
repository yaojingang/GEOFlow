<?php

namespace App\Console\Commands;

use App\Services\CitySubsites\CitySubsiteRolloutService;
use Illuminate\Console\Command;

class RolloutCitySubsitesCommand extends Command
{
    protected $signature = 'geoflow:rollout-city-subsites {--config= : Optional config ID} {--limit= : Override batch size}';

    protected $description = 'Launch scheduled planned city subsites according to daily rollout policy';

    public function handle(CitySubsiteRolloutService $rollout): int
    {
        $configOption = $this->option('config');
        $limitOption = $this->option('limit');

        $result = $rollout->runScheduled(
            $configOption !== null ? (int) $configOption : null,
            $limitOption !== null ? max(1, (int) $limitOption) : null,
            null,
            'scheduled',
        );

        $this->info(sprintf(
            'City subsite rollout finished: %d config(s) checked, %d subsite(s) launched.',
            $result['configs_processed'],
            $result['launched'],
        ));

        return self::SUCCESS;
    }
}
