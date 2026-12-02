<?php

namespace App\Console\Commands;

use App\Services\CitySubsites\ChinaRegionImportService;
use Illuminate\Console\Command;

class SyncChinaRegionsCommand extends Command
{
    protected $signature = 'geoflow:sync-china-regions {--path= : Optional custom JSON file path}';

    protected $description = 'Import or synchronize the built-in China 3-level administrative region library';

    public function handle(ChinaRegionImportService $importer): int
    {
        $path = $this->option('path');
        $count = $importer->import(is_string($path) && trim($path) !== '' ? trim($path) : null);
        $this->info(sprintf('Synchronized %d China administrative regions.', $count));

        return self::SUCCESS;
    }
}
